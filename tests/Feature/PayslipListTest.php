<?php

namespace Tests\Feature;

use App\Jobs\GeneratePayslipPdfs;
use App\Models\EmployeeAuditLog;
use App\Models\PayrollPayslip;
use App\Models\PayrollRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\InteractsWithPayslips;
use Tests\TestCase;

class PayslipListTest extends TestCase
{
    use InteractsWithPayslips;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        Storage::fake(config('hr.disk'));
    }

    public function test_the_run_list_has_exact_keys_defaults_the_mail_note_and_a_view_audit_row(): void
    {
        $run = $this->createF1Run();
        $this->createPayslipLine($run, $this->createEmailableEmployee(['employee_no' => 'EMP-0777', 'last_name' => 'Abad']));
        $url = sprintf(self::PAYSLIPS_URL_FORMAT, $run->id);

        config(['mail.default' => 'log']);
        $response = $this->actAsHr()->getJson($url)->assertOk();

        $response->assertJsonPath('is_mail_log_only', true);
        $this->assertSame(['payslips', 'is_mail_log_only'], array_keys($response->json()));
        $this->assertSame(self::PAYSLIP_ROW_KEYS, array_keys($response->json('payslips.0')));
        $this->assertSame(['Abad', 'Dela Cruz'], array_column(array_column($response->json('payslips'), 'employee'), 'last_name'));
        $this->assertNull($response->json('payslips.0.file_name'));
        $this->assertNull($response->json('payslips.0.payslip_id'));
        $this->assertFalse($response->json('payslips.0.is_generated'));
        $this->assertSame([PayrollPayslip::DELIVERY_NOT_SENT, 0], [$response->json('payslips.0.delivery_status'), $response->json('payslips.0.attempt_count')]);
        $this->assertSame([['payroll_run:'.$run->id]], EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_PAYROLL_VIEW)->pluck('changed_fields')->all());
        $this->assertNull(EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_PAYROLL_VIEW)->value('employee_id'));

        config(['mail.default' => 'array']);
        $this->actAsHr()->getJson($url)->assertJsonPath('is_mail_log_only', false);
        $this->actAsHr()->getJson(sprintf(self::PAYSLIPS_URL_FORMAT, 999999))->assertNotFound();
    }

    public function test_the_employee_list_is_newest_first_with_exact_keys_and_a_view_audit_row(): void
    {
        $employee = $this->createEmailableEmployee();
        $olderRun = $this->createPayslipRun();
        $newerRun = PayrollRun::factory()->posted()->create(['pay_date' => '2091-03-13']);
        $this->createPayslipLine($olderRun, $employee);
        $this->createPayslipLine($newerRun, $employee);
        $this->generatePayslips($olderRun);
        $this->generatePayslips($newerRun);

        $response = $this->actAsHr()->getJson(sprintf(self::EMPLOYEE_PAYSLIPS_URL_FORMAT, $employee->id))->assertOk();

        $this->assertSame([$newerRun->id, $olderRun->id], array_column(array_column($response->json('payslips'), 'payroll_run'), 'id'));
        $this->assertSame(self::EMPLOYEE_PAYSLIP_KEYS, array_keys($response->json('payslips.0')));
        $this->assertSame([true, true], array_column($response->json('payslips'), 'is_generated'));
        $this->assertNull($response->json('payslips.0.payroll_run.pay_period'));
        $this->assertSame($newerRun->run_number, $response->json('payslips.0.payroll_run.run_number'));
        $this->assertSame(['start_date' => '2091-02-01', 'end_date' => '2091-02-15'], $response->json('payslips.1.payroll_run.pay_period'));
        $viewRow = EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_PAYROLL_VIEW)->firstOrFail();
        $this->assertSame([['payslips'], $employee->id], [$viewRow->changed_fields, $viewRow->employee_id]);
        $this->actAsHr()->getJson(sprintf(self::EMPLOYEE_PAYSLIPS_URL_FORMAT, 999999))->assertNotFound();
    }

    public function test_generate_queues_the_job_and_refuses_a_complete_or_unlocked_run(): void
    {
        Queue::fake();
        $run = $this->createF1Run('approved');

        $response = $this->actAsHr()->postJson(sprintf(self::PAYSLIP_GENERATE_URL_FORMAT, $run->id))->assertOk();

        $this->assertCount(1, $response->json('payslips'));
        Queue::assertPushed(GeneratePayslipPdfs::class, fn (GeneratePayslipPdfs $job) => $job->payrollRunId === $run->id);

        $this->generatePayslips($run);
        $this->actAsHr()->postJson(sprintf(self::PAYSLIP_GENERATE_URL_FORMAT, $run->id))->assertUnprocessable()->assertJsonValidationErrors(['run']);

        $computedRun = $this->createF1Run('computed');
        $this->actAsHr()->postJson(sprintf(self::PAYSLIP_GENERATE_URL_FORMAT, $computedRun->id))->assertUnprocessable()->assertJsonValidationErrors(['status']);
        $this->actAsHr()->postJson(sprintf(self::PAYSLIP_GENERATE_URL_FORMAT, 999999))->assertNotFound();
    }

    public function test_the_run_flags_follow_the_status_and_the_generated_count(): void
    {
        $expectations = [
            // status, generated lines => can_generate, can_download, can_email
            ['computed', 0, false, false, false],
            ['computed', 1, false, false, false],
            ['approved', 0, true, false, false],
            ['approved', 1, false, true, false],
            ['posted', 0, true, false, false],
            ['posted', 1, false, true, true],
            ['paid', 0, true, false, false],
            ['paid', 1, false, true, true],
        ];

        foreach ($expectations as [$runState, $generatedCount, $canGenerate, $canDownload, $canEmail]) {
            $run = $this->createF1Run($runState);
            $generatedCount === 1 && $run->payslips()->doesntExist() && $this->forceGenerated($run);

            $runBody = $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id)->assertOk()->json('payroll_run');

            $this->assertSame(
                [$generatedCount, $canGenerate, $canDownload, $canEmail],
                [$runBody['generated_payslip_count'], $runBody['can_generate_payslips'], $runBody['can_download_payslips'], $runBody['can_email_payslips']],
                $runState.' '.$generatedCount,
            );
        }
    }

    // a generated row without a render, for the states a job refuses to touch
    private function forceGenerated(PayrollRun $run): void
    {
        PayrollPayslip::factory()->generated()->create(['payroll_run_line_id' => $run->lines()->firstOrFail()->id]);
    }
}
