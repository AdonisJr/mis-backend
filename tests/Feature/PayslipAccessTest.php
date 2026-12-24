<?php

namespace Tests\Feature;

use App\Models\EmployeeAuditLog;
use App\Models\PayrollPayslip;
use App\Models\PayrollRun;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\InteractsWithPayslips;
use Tests\TestCase;

class PayslipAccessTest extends TestCase
{
    use InteractsWithPayslips;
    use RefreshDatabase;

    private const PAYSLIP_ROUTES = [
        ['GET', self::PAYSLIPS_URL_FORMAT],
        ['POST', self::PAYSLIP_GENERATE_URL_FORMAT],
        ['GET', self::PAYSLIP_BATCH_URL_FORMAT],
        ['GET', self::PAYSLIP_FILE_URL_FORMAT],
        ['GET', self::EMPLOYEE_PAYSLIPS_URL_FORMAT],
        ['POST', self::PAYSLIP_EMAILS_URL_FORMAT],
        ['POST', self::PAYSLIP_RESEND_URL_FORMAT],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        Storage::fake(config('hr.disk'));
    }

    private function callPayslipRoute(array $route, ?string $token): int
    {
        $client = $token === null ? $this : $this->withToken($token);
        $this->app->make('auth')->forgetGuards();

        return $client->json($route[0], sprintf($route[1], 1), $route[0] === 'POST' ? ['scope' => 'all'] : [])->getStatusCode();
    }

    private function countPdfPages(string $pdfBytes): int
    {
        return preg_match_all('#/Type\s*/Page(?![a-z])#', $pdfBytes);
    }

    public function test_guests_get_401_on_the_seven_routes(): void
    {
        foreach (self::PAYSLIP_ROUTES as $route) {
            $this->assertSame(401, $this->callPayslipRoute($route, null), $route[1]);
        }
    }

    public function test_the_other_roles_get_403_on_the_seven_routes(): void
    {
        foreach (['registrar', 'cashier', 'accountant', 'teacher', 'studentAccount', 'parentAccount'] as $roleState) {
            $token = $this->createTokenFor(User::factory()->{$roleState}()->create(['email' => $roleState.'@school.test']));

            foreach (self::PAYSLIP_ROUTES as $route) {
                $this->assertSame(403, $this->callPayslipRoute($route, $token), $roleState.' '.$route[1]);
            }
        }
    }

    public function test_hr_and_admin_reach_the_seven_routes_without_a_server_error(): void
    {
        foreach ([$this->hrToken, $this->createHrAdminToken()] as $token) {
            foreach (self::PAYSLIP_ROUTES as $route) {
                $statusCode = $this->callPayslipRoute($route, $token);
                $this->assertNotContains($statusCode, [401, 403], $route[1]);
                $this->assertLessThan(500, $statusCode, $route[1]);
            }
        }
    }

    public function test_the_seven_routes_carry_the_hr_roles(): void
    {
        $hrMiddleware = 'role:'.implode(',', Role::HR_ROLES);
        $payslipRoutes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/mis/hr/') && str_contains($route->uri(), 'payslip'));

        $this->assertCount(7, $payslipRoutes);
        foreach ($payslipRoutes as $route) {
            $this->assertContains($hrMiddleware, $route->gatherMiddleware(), $route->uri());
        }
    }

    public function test_a_single_download_serves_the_stored_bytes_inline_and_writes_one_audit_row(): void
    {
        $run = $this->createF1Run();
        $this->generatePayslips($run);
        $payslip = $run->payslips()->firstOrFail();

        $response = $this->actAsHr()->get(sprintf(self::PAYSLIP_FILE_URL_FORMAT, $payslip->id))->assertOk();

        $response->assertHeader('Content-Type', 'application/pdf');
        $response->assertHeader('Content-Disposition', 'inline; filename="payslip-'.$run->run_number.'-EMP-0123.pdf"');
        $this->assertSame(Storage::disk(config('hr.disk'))->get($payslip->file_path), $response->streamedContent());
        $auditRows = EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_PAYSLIP_DOWNLOAD)->get();
        $this->assertSame([['payroll_run_line:'.$payslip->payroll_run_line_id]], $auditRows->pluck('changed_fields')->all());
        $this->assertSame($payslip->line->employee_id, $auditRows->first()->employee_id);
    }

    public function test_c9_a_missing_or_ungenerated_payslip_is_404_and_writes_no_audit_row(): void
    {
        $payslip = PayrollPayslip::factory()->create();

        $this->actAsHr()->getJson(sprintf(self::PAYSLIP_FILE_URL_FORMAT, $payslip->id))->assertNotFound()->assertExactJson(['message' => 'No file is attached to this record.']);
        $this->actAsHr()->getJson(sprintf(self::PAYSLIP_FILE_URL_FORMAT, 999999))->assertNotFound();

        $this->assertSame(0, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_PAYSLIP_DOWNLOAD)->count());
    }

    public function test_c10_the_batch_holds_only_generated_lines_unprotected_with_one_audit_row(): void
    {
        $run = $this->createF1Run();
        $this->generatePayslips($run);
        $this->createPayslipLine($run, $this->createEmailableEmployee(['employee_no' => 'EMP-0777', 'last_name' => 'Zed']));

        $response = $this->actAsHr()->get(sprintf(self::PAYSLIP_BATCH_URL_FORMAT, $run->id))->assertOk();

        $response->assertHeader('Content-Type', 'application/pdf');
        $response->assertHeader('Content-Disposition', 'attachment; filename="payslips-'.$run->run_number.'.pdf"');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringNotContainsString('/Encrypt', $response->getContent());
        $this->assertSame(1, $this->countPdfPages($response->getContent()));
        $this->assertSame(1, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_PAYSLIP_DOWNLOAD)->count());
    }

    public function test_a_batch_with_nothing_generated_is_422_and_writes_no_audit_row(): void
    {
        $run = $this->createF1Run();

        $this->actAsHr()->getJson(sprintf(self::PAYSLIP_BATCH_URL_FORMAT, $run->id))->assertUnprocessable()->assertJsonValidationErrors(['run']);

        $this->assertSame(0, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_PAYSLIP_DOWNLOAD)->count());
        $this->assertInstanceOf(PayrollRun::class, $run);
    }
}
