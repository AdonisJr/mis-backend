<?php

namespace Tests\Feature;

use App\Jobs\GeneratePayslipPdfs;
use App\Models\EmployeeLoan;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\PayrollPayslip;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use App\Models\Position;
use App\Support\PayslipDataBuilder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Feature\Concerns\InteractsWithPayslips;
use Tests\TestCase;

class PayslipGenerationTest extends TestCase
{
    use InteractsWithPayslips;
    use RefreshDatabase;

    private const SCHOOL_NAME = 'San Roque Parochial High School';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        Storage::fake(config('hr.disk'));
        config(['payroll.school_name' => self::SCHOOL_NAME]);
    }

    /** @return array<string, mixed> */
    private function buildPageData(PayrollPayslip $payslip): array
    {
        return (new PayslipDataBuilder($payslip->load('line.items', 'line.run.payPeriod')))->build();
    }

    private function findOnlyPayslip(PayrollRun $run): PayrollPayslip
    {
        return $run->payslips()->firstOrFail();
    }

    public function test_the_f1_page_data_is_built_from_the_frozen_line_and_the_snapshot(): void
    {
        $run = $this->createF1Run();
        $this->generatePayslips($run);

        $pageData = $this->buildPageData($this->findOnlyPayslip($run));

        $this->assertSame(self::DTO_KEYS, array_keys($pageData));
        $this->assertSame(self::SCHOOL_NAME, $pageData['school_name']);
        $this->assertSame(['run_number' => $run->run_number, 'type' => 'regular', 'pay_date' => '2091-02-13', 'period_start' => '2091-02-01', 'period_end' => '2091-02-15'], $pageData['payroll_run']);
        $this->assertSame(['employee_no' => 'EMP-0123', 'name' => 'Dela Cruz, Juan', 'department' => 'Registrar Office', 'position' => 'Guidance Counselor', 'pay_basis' => 'monthly', 'rate' => '30000.00'], $pageData['employee']);
        $this->assertSame([['name' => 'Basic Pay', 'amount' => '15000.00'], ['name' => 'Tardiness', 'amount' => '-120.00']], $pageData['earnings']);
        $this->assertSame(['14880.00', '3337.50', '11542.50', '0.00'], [$pageData['gross_pay'], $pageData['total_deductions'], $pageData['net_pay'], $pageData['deferred']]);
        $this->assertSame('8000.00', $pageData['deductions'][4]['remaining_balance']);
        $this->assertSame(['gross_pay' => '14880.00', 'withholding_tax' => '1012.50', 'employee_shares' => '1325.00'], $pageData['year_to_date']);
    }

    public function test_zero_amount_and_employer_items_are_left_out_of_the_page(): void
    {
        $run = $this->createF1Run();
        $this->generatePayslips($run);

        $pageData = $this->buildPageData($this->findOnlyPayslip($run));

        $this->assertSame(
            ['SSS Employee Share', 'PhilHealth Employee Share', 'Pag-IBIG Employee Share', 'Withholding Tax', 'SSS Loan'],
            array_column($pageData['deductions'], 'name'),
        );
        $this->assertSame([null, null, null, null, '8000.00'], array_column($pageData['deductions'], 'remaining_balance'));
    }

    public function test_the_unprotected_master_is_stored_under_the_run_and_line(): void
    {
        $run = $this->createF1Run();
        $line = $run->lines()->firstOrFail();

        $this->generatePayslips($run);

        $payslip = $line->payslip()->firstOrFail();
        $expectedPath = 'hr/payslips/'.$run->id.'/'.$line->id.'.pdf';
        $masterBytes = Storage::disk(config('hr.disk'))->get($expectedPath);
        $this->assertSame($expectedPath, $payslip->file_path);
        $this->assertSame('payslip-'.$run->run_number.'-EMP-0123.pdf', $payslip->file_name);
        $this->assertSame(strlen($masterBytes), $payslip->file_size);
        $this->assertStringStartsWith('%PDF-', $masterBytes);
        $this->assertStringNotContainsString('/Encrypt', $masterBytes);
        $this->assertNotNull($payslip->generated_at);
        $this->assertNull($payslip->generation_error);
        $this->assertSame(PayrollPayslip::DELIVERY_NOT_SENT, $payslip->delivery_status);
    }

    public function test_c7_the_job_runs_twice_and_keeps_one_row_and_the_first_generation(): void
    {
        $run = $this->createF1Run();
        $this->generatePayslips($run);
        $firstGeneratedAt = $this->findOnlyPayslip($run)->generated_at;

        $this->travel(5)->minutes();
        $this->generatePayslips($run);

        $this->assertSame(1, PayrollPayslip::count());
        $this->assertTrue($firstGeneratedAt->equalTo($this->findOnlyPayslip($run)->generated_at));
    }

    public function test_c6_a_tampered_line_gets_an_error_and_the_other_line_is_still_generated(): void
    {
        $run = $this->createF1Run();
        $tamperedLine = $run->lines()->firstOrFail();
        $tamperedLine->forceFill(['net_pay' => '11542.51'])->save();
        $this->createGeneratedPayslip($run, ['employee_no' => 'EMP-0456', 'last_name' => 'Zamora']);

        $this->generatePayslips($run);

        $tamperedPayslip = $tamperedLine->payslip()->firstOrFail();
        $this->assertSame(PayrollPayslip::GENERATION_FAILED_MESSAGE, $tamperedPayslip->generation_error);
        $this->assertNull($tamperedPayslip->file_path);
        $this->assertNull($tamperedPayslip->generated_at);
        $this->assertSame(1, $run->payslips()->whereNotNull('generated_at')->count());
    }

    public function test_tc018_a_failed_storage_write_leaves_an_error_and_no_file_while_the_other_line_is_generated(): void
    {
        $run = $this->createF1Run();
        $firstLine = $run->lines()->firstOrFail();
        $secondLine = $this->createPayslipLine($run, $this->createEmailableEmployee(['employee_no' => 'EMP-0456', 'last_name' => 'Zamora']));
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')->once()->andReturn(false);
        $disk->shouldReceive('put')->once()->andReturn(true);
        Storage::shouldReceive('disk')->with(config('hr.disk'))->andReturn($disk);

        $this->generatePayslips($run);

        $failedPayslip = $firstLine->payslip()->firstOrFail();
        $this->assertSame(PayrollPayslip::GENERATION_FAILED_MESSAGE, $failedPayslip->generation_error);
        $this->assertNull($failedPayslip->file_path);
        $this->assertNotNull($secondLine->payslip()->firstOrFail()->generated_at);
    }

    public function test_a_snapshot_failure_leaves_a_failed_row_that_a_later_run_generates(): void
    {
        $run = $this->createF1Run();
        $line = $run->lines()->firstOrFail();
        // an unreadable loan balance makes the snapshot builder throw (SQLite stores any text in a decimal column)
        DB::table('employee_loans')->where('employee_id', $line->employee_id)->update(['balance' => 'unreadable']);

        $this->generatePayslips($run);

        $failedPayslip = $line->payslip()->firstOrFail();
        $this->assertNull($failedPayslip->snapshot);
        $this->assertSame(PayrollPayslip::GENERATION_FAILED_MESSAGE, $failedPayslip->generation_error);

        DB::table('employee_loans')->where('employee_id', $line->employee_id)->update(['balance' => '8000.00']);
        $this->generatePayslips($run);

        $generatedPayslip = $line->payslip()->firstOrFail();
        $this->assertNotNull($generatedPayslip->snapshot);
        $this->assertNotNull($generatedPayslip->generated_at);
        $this->assertNull($generatedPayslip->generation_error);
    }

    public function test_a_second_dispatch_is_dropped_and_a_long_run_continues_in_slices(): void
    {
        Queue::fake();
        $run = $this->createF1Run();
        $secondLine = $this->createPayslipLine($run, $this->createEmailableEmployee(['employee_no' => 'EMP-0456', 'last_name' => 'Zamora']));

        GeneratePayslipPdfs::dispatch($run->id);
        GeneratePayslipPdfs::dispatch($run->id);

        Queue::assertPushed(GeneratePayslipPdfs::class, 1);

        // the fake queue never starts a job, so the uniqueness lock is released by hand
        Cache::lock(sprintf('laravel_unique_job:%s:%d', GeneratePayslipPdfs::class, $run->id))->forceRelease();
        // every new row costs more than a slice, so the first slice stops after one line
        PayrollPayslip::created(fn () => $this->travel(GeneratePayslipPdfs::SLICE_SECONDS + 10)->seconds());
        $firstLineId = (int) $run->lines()->orderBy('id')->value('id');
        (new GeneratePayslipPdfs($run->id))->handle();

        $this->assertSame(1, $run->payslips()->whereNotNull('generated_at')->count());
        Queue::assertPushed(GeneratePayslipPdfs::class, fn (GeneratePayslipPdfs $job) => $job->afterLineId === $firstLineId);

        (new GeneratePayslipPdfs($run->id, $firstLineId))->handle();

        $this->assertNotNull($secondLine->payslip()->firstOrFail()->generated_at);
        Queue::assertPushed(GeneratePayslipPdfs::class, 2);
    }

    public function test_the_snapshot_is_reused_when_a_payslip_is_rendered_again(): void
    {
        $run = $this->createF1Run();
        $line = $run->lines()->firstOrFail();
        $loan = EmployeeLoan::where('employee_id', $line->employee_id)->firstOrFail();
        $reservingLine = PayrollRunLine::factory()->create(['payroll_run_id' => PayrollRun::factory()->approved()->create()->id]);
        PayrollRunItem::factory()->loan($loan)->create(['payroll_run_line_id' => $reservingLine->id, 'amount' => '500.00']);
        $leaveType = LeaveType::factory()->create(['name' => 'Service Incentive Leave']);
        LeaveBalance::factory()->create(['employee_id' => $line->employee_id, 'leave_type_id' => $leaveType->id, 'accrued' => '5.00', 'used' => '1.50']);

        $this->generatePayslips($run);
        $line->employee->position->forceFill(['title' => 'Principal'])->save();
        $loan->forceFill(['balance' => '1.00'])->save();
        $payslip = $line->payslip()->firstOrFail();
        $payslip->forceFill(['generated_at' => null, 'file_path' => null])->save();
        $this->generatePayslips($run);

        $pageData = $this->buildPageData($payslip->refresh());
        $this->assertSame('Guidance Counselor', $pageData['employee']['position']);
        $this->assertSame('7500.00', $pageData['deductions'][4]['remaining_balance']);
        $this->assertSame([['leave_type' => 'Service Incentive Leave', 'available' => '3.50']], $pageData['leave_balances']);
    }

    public function test_c12_a_draft_computed_or_cancelled_run_writes_nothing(): void
    {
        foreach (['', 'computed', 'cancelled'] as $runState) {
            $run = $this->createPayslipRun($runState);
            $this->createPayslipLine($run, $this->createEmailableEmployee(['employee_no' => 'EMP-'.fake()->unique()->numerify('####'), 'last_name' => fake()->unique()->lastName()]));

            $this->generatePayslips($run);
        }

        $this->assertSame(0, PayrollPayslip::count());
        $this->assertSame([], Storage::disk(config('hr.disk'))->allFiles());
    }

    public function test_approving_a_run_pushes_the_job_once_and_a_refused_approval_pushes_nothing_c13(): void
    {
        $refusedRun = PayrollRun::factory()->create();
        $this->approveViaApi($refusedRun)->assertUnprocessable();
        Queue::assertNotPushed(GeneratePayslipPdfs::class);

        $this->createFullFortnightEmployee();
        $run = $this->createComputedRun();
        $this->approveViaApi($run)->assertOk();

        Queue::assertPushed(GeneratePayslipPdfs::class, 1);
        Queue::assertPushed(GeneratePayslipPdfs::class, fn (GeneratePayslipPdfs $job) => $job->payrollRunId === $run->id);
    }

    public function test_an_off_cycle_run_has_no_period_in_the_page_data(): void
    {
        $run = PayrollRun::factory()->posted()->create(['pay_date' => '2091-02-13']);
        $this->createPayslipLine($run, $this->createEmailableEmployee(['position_id' => Position::factory()->create()->id]));
        $this->generatePayslips($run);

        $pageData = $this->buildPageData($this->findOnlyPayslip($run));

        $this->assertSame('off_cycle', $pageData['payroll_run']['type']);
        $this->assertNull($pageData['payroll_run']['period_start']);
        $this->assertNull($pageData['payroll_run']['period_end']);
    }
}
