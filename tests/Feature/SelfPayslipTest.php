<?php

namespace Tests\Feature;

use App\Models\EmployeeAuditLog;
use App\Models\PayrollPayslip;
use App\Models\PostingMapping;
use App\Models\User;
use App\Notifications\PayslipAvailableNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Feature\Concerns\InteractsWithPayslips;
use Tests\Feature\Concerns\InteractsWithSelfService;
use Tests\TestCase;

class SelfPayslipTest extends TestCase
{
    use InteractsWithPayslips;
    use InteractsWithSelfService;
    use RefreshDatabase;

    private const PAYSLIPS_ME_URL = self::ME_URL.'/payslips';

    private User $employeeUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        Storage::fake(config('hr.disk'));
        $this->employeeUser = $this->createSelfServiceUser(['employee_no' => 'EMP-0123', 'last_name' => 'Dela Cruz', 'first_name' => 'Juan', 'birth_date' => '1990-07-04', 'personal_email' => self::F1_EMAIL]);
    }

    private function createOwnPayslip(string $runState): PayrollPayslip
    {
        $run = $this->createPayslipRun($runState);
        $line = $this->createPayslipLine($run, $this->employeeUser->employee);
        $this->generatePayslips($run);

        return $line->refresh()->payslip;
    }

    public function test_lists_only_own_payslips_of_posted_and_paid_runs(): void
    {
        $postedPayslip = $this->createOwnPayslip('posted');
        $this->createOwnPayslip('approved');
        $this->createGeneratedPayslip($this->createPayslipRun('posted'));

        $listResponse = $this->actAsUser($this->employeeUser)->getJson(self::PAYSLIPS_ME_URL)->assertOk();

        $this->assertSame([$postedPayslip->id], $listResponse->json('payslips.*.id'));
        $this->assertSame(self::EMPLOYEE_PAYSLIP_KEYS, array_keys($listResponse->json('payslips.0')));
    }

    public function test_download_serves_the_pdf_and_writes_one_audit_row(): void
    {
        $ownPayslip = $this->createOwnPayslip('posted');

        $this->actAsUser($this->employeeUser)->get(self::PAYSLIPS_ME_URL.'/'.$ownPayslip->id.'/file')->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->assertSame(1, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_PAYSLIP_DOWNLOAD)->where('employee_id', $this->employeeUser->employee->id)->count());
    }

    public function test_another_employees_payslip_is_404_and_writes_no_audit_row(): void
    {
        $otherPayslip = $this->createGeneratedPayslip($this->createPayslipRun('posted'));

        $this->actAsUser($this->employeeUser)->getJson(self::PAYSLIPS_ME_URL.'/'.$otherPayslip->id.'/file')->assertNotFound();

        $this->assertSame(0, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_PAYSLIP_DOWNLOAD)->count());
    }

    public function test_a_payslip_of_an_approved_run_is_404(): void
    {
        $approvedPayslip = $this->createOwnPayslip('approved');

        $this->actAsUser($this->employeeUser)->getJson(self::PAYSLIPS_ME_URL.'/'.$approvedPayslip->id.'/file')->assertNotFound();
        $this->assertSame(0, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_PAYSLIP_DOWNLOAD)->count());
    }

    public function test_posted_generation_notifies_once(): void
    {
        $run = $this->createPayslipRun('posted');
        $this->createPayslipLine($run, $this->employeeUser->employee);
        $loginlessLine = $this->createPayslipLine($run, $this->createEmailableEmployee(['employee_no' => 'EMP-0999']));

        $this->generatePayslips($run);
        $this->generatePayslips($run);

        $notifications = $this->employeeUser->notifications;
        $this->assertCount(1, $notifications);
        $this->assertSame(
            [PayslipAvailableNotification::KIND, $this->employeeUser->employee->payrollRunLines()->firstOrFail()->payslip->id, null, 'Payslip available', 'Your payslip for pay date '.self::F1_PAY_DATE.' ('.$run->run_number.') is available.'],
            [$notifications[0]->data['kind'], $notifications[0]->data['subject_id'], $notifications[0]->data['status'], $notifications[0]->data['title'], $notifications[0]->data['body']],
        );
        $this->assertTrue($loginlessLine->refresh()->payslip->isGenerated());
        $this->assertNull($loginlessLine->payslip->generation_error);
    }

    public function test_generation_of_an_approved_run_notifies_only_at_posting(): void
    {
        $this->employeeUser->employee()->delete();
        $payrollUser = User::factory()->employee()->create();
        $this->createFullFortnightEmployee(['user_id' => $payrollUser->id]);
        $run = $this->createComputedRun();
        $mappingRow = PostingMapping::where('purpose', PostingMapping::PURPOSE_SALARIES_PAYABLE)->firstOrFail()->only(['purpose', 'account_id']);
        $this->unmapPurpose(PostingMapping::PURPOSE_SALARIES_PAYABLE);
        $this->approveViaApi($run)->assertOk()->assertJsonPath('payroll_run.status', 'approved');
        $this->generatePayslips($run);

        $this->assertSame(1, $run->payslips()->whereNotNull('generated_at')->count());
        $this->assertSame(0, $payrollUser->notifications()->count());

        PostingMapping::create($mappingRow);
        $this->actAsAdmin()->postJson(self::UNPOSTED_EVENTS_URL.'/post')->assertOk()->assertJsonPath('posted_count', 1);
        $this->generatePayslips($run);

        $this->assertSame('posted', $run->refresh()->status);
        $this->assertSame(1, $payrollUser->notifications()->count());
    }

    public function test_failing_notification_keeps_posting_and_generation(): void
    {
        Exceptions::fake();
        $this->mock(ChannelManager::class, fn ($channelManager) => $channelManager->shouldReceive('send')->andThrow(new RuntimeException('notification channel down')));
        $this->employeeUser->employee()->delete();
        $payrollUser = User::factory()->employee()->create();
        $this->createFullFortnightEmployee(['user_id' => $payrollUser->id]);
        $run = $this->createComputedRun();

        $this->approveViaApi($run)->assertOk();
        $this->generatePayslips($run);

        $this->assertSame('posted', $run->refresh()->status);
        $payslip = $run->payslips()->firstOrFail();
        $this->assertTrue($payslip->isGenerated());
        $this->assertNull($payslip->generation_error);
        Exceptions::assertReported(RuntimeException::class);
        $this->assertSame(0, $payrollUser->notifications()->count());
    }
}
