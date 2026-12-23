<?php

namespace Tests\Feature;

use App\Http\Controllers\FinalPayController;
use App\Http\Requests\StoreFinalPayRunRequest;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanPayment;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveType;
use App\Models\PayrollCarriedDay;
use App\Models\PayrollDeferral;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use App\Models\TaxAnnualization;
use App\Support\PayrollRunApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithYearEndPayroll;
use Tests\TestCase;

class FinalPayTest extends TestCase
{
    use InteractsWithYearEndPayroll;
    use RefreshDatabase;

    private const FINAL_PAY_SUMMARY_KEYS = [
        'employee', 'separation_date', 'due_date', 'days_remaining', 'is_overdue', 'salary_paid_through', 'thirteenth_month',
        'leave_conversions', 'loans', 'open_deferral_total', 'open_carried_days', 'final_pay_run',
    ];

    private const THIRTEENTH_SUMMARY_KEYS = ['basic_pay', 'basic_deductions', 'thirteenth_month_basic', 'entitlement', 'paid_to_date', 'due', 'exempt', 'taxable'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function buildFinalPayUrl(Employee $employee): string
    {
        return self::EMPLOYEES_URL.'/'.$employee->id.'/final-pay';
    }

    private function createFinalPayRun(Employee $employee, string $payDate = '2091-07-15'): int
    {
        return $this->actAsHr()->postJson($this->buildFinalPayUrl($employee), ['pay_date' => $payDate])->assertCreated()->json('payroll_run.id');
    }

    // twelve locked lines of 13050.00 basic, 12000.00 taxable pay and 237.45 tax, paid from 2091-01-15 to 2091-06-30
    private function createHalfYear(Employee $employee): void
    {
        foreach (range(1, 6) as $month) {
            foreach ([sprintf('2091-%02d-15', $month), sprintf('2091-%02d-28', $month)] as $payDate) {
                $line = $this->createLockedYearLine($employee, ['pay_date' => $payDate, 'taxable_pay' => '12000.00', 'withholding_tax' => '237.45']);
                $this->addBasicItems($line, '13050.00');
            }
        }
    }

    private function addSilBalance(Employee $employee, int $year, string $days): void
    {
        LeaveBalance::factory()->withAccrued($days)->create(['employee_id' => $employee->id, 'leave_type_id' => LeaveType::where('code', 'SIL')->value('id'), 'year' => $year]);
    }

    private function addSssLoan(Employee $employee, string $balance): EmployeeLoan
    {
        return EmployeeLoan::factory()->create([
            'employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('SSS_LOAN')->id,
            'principal' => $balance, 'amortization' => '3000.00', 'balance' => $balance, 'start_date' => '2091-01-01',
        ]);
    }

    // example 24: the leaver of 2091-06-30 with a half year of pay, 5 days of SIL and a 30,000.00 SSS loan
    private function createExample24Employee(): Employee
    {
        $employee = $this->createSeparatedEmployee('2091-06-30');
        $this->createHalfYear($employee);
        $this->addSilBalance($employee, 2091, '5.00');
        $this->addSssLoan($employee, '30000.00');

        return $employee;
    }

    public function test_example_24_final_pay_clears_the_loan_up_to_the_net(): void
    {
        $employee = $this->createExample24Employee();
        $runId = $this->createFinalPayRun($employee);

        $this->computeViaApi($runId)->assertOk();

        $run = PayrollRun::findOrFail($runId);
        $line = $this->findLine($run, $employee);
        $this->assertSame('2091-06-30', $run->data_through->toDateString());
        $this->assertSame(['THIRTEENTH_MONTH' => '13050.00', 'LEAVE_CONVERSION' => '6000.00', 'SSS_LOAN' => '21899.40', 'TAX_REFUND' => '2849.40'], $this->listItemAmounts($line));
        $this->assertSame(['8100.60', '21899.40', '0.00', '6000.00'], [$line->items->firstWhere('code', 'SSS_LOAN')->deferred_amount, $line->gross_pay, $line->net_pay, $line->taxable_pay]);
        $this->assertSame('5.00', $line->items->firstWhere('code', 'LEAVE_CONVERSION')->quantity);
        $this->assertSame('1200.0000', $line->items->firstWhere('code', 'LEAVE_CONVERSION')->rate);
        EmployeeLoan::query()->update(['balance' => '29000.00']);

        $this->approveRunViaApi($runId)->assertUnprocessable()->assertJsonPath('errors.run.0', PayrollRunApproval::INPUTS_CHANGED_MESSAGE);

        $this->assertSame([0, 0, PayrollRun::STATUS_COMPUTED], [TaxAnnualization::count(), LeaveBalanceEntry::count(), $run->refresh()->status]);
        EmployeeLoan::query()->update(['balance' => '30000.00']);
        $this->approveRunViaApi($runId)->assertOk()->assertJsonPath('payroll_run.status', PayrollRun::STATUS_PAID);

        $loan = EmployeeLoan::sole();
        $this->assertSame('21899.40', EmployeeLoanPayment::sole()->amount);
        $this->assertSame(['8100.60', 'active', 0], [$loan->balance, $loan->status, PayrollDeferral::count()]);
        $balance = LeaveBalance::where('employee_id', $employee->id)->where('year', 2091)->sole();
        $this->assertSame(['-5.00', '0.00'], [LeaveBalanceEntry::where('entry_key', 'cash_conversion')->sole()->amount, (string) $balance->findAvailable()]);
        $this->assertSame(['2849.40', '0.00', 2091], [TaxAnnualization::sole()->tax_refund, TaxAnnualization::sole()->additional_tax, TaxAnnualization::sole()->year]);
        $this->actAsHr()->getJson($this->buildFinalPayUrl($employee))->assertOk()->assertJsonPath('final_pay.due_date', '2091-07-30');
    }

    public function test_summary_shows_the_due_date_and_days_remaining_with_inclusive_edges(): void
    {
        $employee = $this->createSeparatedEmployee('2030-08-01');
        $this->addSilBalance($employee, 2030, '5.00');
        $this->addSssLoan($employee, '1000.00');
        $period = $this->createPeriod();
        $regularRun = PayrollRun::factory()->regular($period)->approved()->create();
        $this->createLockedLineIn($regularRun, $employee);
        $this->travelToManila('2030-08-30 12:00:00');

        $response = $this->actAsHr()->getJson($this->buildFinalPayUrl($employee))->assertOk();

        $summary = $response->json('final_pay');
        $this->assertSame(['final_pay'], array_keys($response->json()));
        $this->assertSame(self::FINAL_PAY_SUMMARY_KEYS, array_keys($summary));
        $this->assertSame(self::THIRTEENTH_SUMMARY_KEYS, array_keys($summary['thirteenth_month']));
        $this->assertSame(['2030-08-01', '2030-08-31', 1, false, $period->end_date->toDateString()], [$summary['separation_date'], $summary['due_date'], $summary['days_remaining'], $summary['is_overdue'], $summary['salary_paid_through']]);
        $this->assertSame(['5.00', '1200.0000', '6000.00'], [$summary['leave_conversions'][0]['days'], $summary['leave_conversions'][0]['daily_rate'], $summary['leave_conversions'][0]['amount']]);
        $this->assertSame(['id', 'code', 'name'], array_keys($summary['leave_conversions'][0]['leave_type']));
        $this->assertSame(['id', 'pay_item_type', 'balance', 'available_balance'], array_keys($summary['loans'][0]));
        $this->assertSame(['0.00', 0, null], [$summary['open_deferral_total'], $summary['open_carried_days'], $summary['final_pay_run']]);
        $this->assertSame(['final_pay'], $this->readLastAuditFields('payroll_view'));

        $this->travelToManila('2030-08-31 12:00:00');
        $this->actAsHr()->getJson($this->buildFinalPayUrl($employee))->assertJsonPath('final_pay.days_remaining', 0)->assertJsonPath('final_pay.is_overdue', false);
        $this->travelToManila('2030-09-01 12:00:00');
        $this->actAsHr()->getJson($this->buildFinalPayUrl($employee))->assertJsonPath('final_pay.days_remaining', -1)->assertJsonPath('final_pay.is_overdue', true);

        $runId = $this->createFinalPayRun($employee, '2030-09-01');
        $this->actAsHr()->getJson($this->buildFinalPayUrl($employee))->assertJsonPath('final_pay.final_pay_run', ['id' => $runId, 'run_number' => null, 'status' => 'draft']);
        $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/cancel', ['reason' => 'Created by mistake'])->assertOk();
        $this->actAsHr()->getJson($this->buildFinalPayUrl($employee))->assertJsonPath('final_pay.final_pay_run', null);
        $this->createFinalPayRun($employee, '2030-09-01');
    }

    private function createLockedLineIn(PayrollRun $run, Employee $employee): void
    {
        PayrollRunLine::factory()->create(['payroll_run_id' => $run->id, 'employee_id' => $employee->id]);
    }

    public function test_create_refuses_an_active_employee_and_a_second_live_final_pay(): void
    {
        $active = $this->createYearEndEmployee();
        $leaver = $this->createSeparatedEmployee();

        $this->actAsHr()->postJson($this->buildFinalPayUrl($active), ['pay_date' => '2091-07-15'])->assertUnprocessable()->assertExactJson(['message' => FinalPayController::NOT_SEPARATED_MESSAGE]);
        $this->actAsHr()->getJson($this->buildFinalPayUrl($active))->assertUnprocessable()->assertExactJson(['message' => FinalPayController::NOT_SEPARATED_MESSAGE]);
        $this->actAsHr()->postJson(self::EMPLOYEES_URL.'/999999/final-pay', ['pay_date' => '2091-07-15'])->assertNotFound();
        $this->createFinalPayRun($leaver);

        $this->actAsHr()->postJson($this->buildFinalPayUrl($leaver), ['pay_date' => '2091-07-16'])->assertUnprocessable()->assertExactJson(['message' => FinalPayController::HAS_FINAL_PAY_MESSAGE]);
        $this->actAsHr()->postJson($this->buildFinalPayUrl($leaver), [])->assertUnprocessable()->assertJsonValidationErrors(['pay_date']);
        $this->assertSame(1, PayrollRun::where('purpose', PayrollRun::PURPOSE_FINAL_PAY)->count());
    }

    public function test_create_refuses_open_runs_before_separation(): void
    {
        $blocked = $this->createSeparatedEmployee('2091-06-30');
        $free = $this->createSeparatedEmployee('2091-06-30');
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'off_cycle', 'pay_date' => '2091-06-15', 'employee_ids' => [$blocked->id]])->assertCreated();
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'off_cycle', 'pay_date' => '2091-07-15', 'employee_ids' => [$free->id]])->assertCreated();

        $this->actAsHr()->postJson($this->buildFinalPayUrl($blocked), ['pay_date' => '2091-07-15'])->assertUnprocessable()
            ->assertExactJson(['message' => FinalPayController::OPEN_RUNS_BEFORE_SEPARATION_MESSAGE]);

        $this->createFinalPayRun($free);
    }

    public function test_a_final_pay_paid_next_year_uses_the_separation_year(): void
    {
        $leaver = $this->createSeparatedEmployee('2091-12-20');
        $this->addBasicItems($this->createLockedYearLine($leaver, ['pay_date' => '2091-06-30']), '156600.00');
        $runId = $this->createFinalPayRun($leaver, '2092-01-10');

        $this->computeViaApi($runId)->assertOk();

        $line = $this->findLine(PayrollRun::findOrFail($runId), $leaver);
        $this->assertSame(['THIRTEENTH_MONTH' => '13050.00'], $this->listItemAmounts($line));
        $this->assertSame('13th month 2091', $line->items->first()->remarks);
        $this->approveRunViaApi($runId)->assertOk();
        $this->assertSame(2091, TaxAnnualization::sole()->year);
        $this->createThirteenthMonthRun([$leaver->id])->assertUnprocessable()->assertJsonValidationErrors(['employee_ids.0']);
        $this->createAnnualizationRun([$leaver->id])->assertUnprocessable()->assertJsonValidationErrors(['employee_ids.0']);
    }

    public function test_pay_date_before_separation_is_refused_and_the_same_day_is_accepted(): void
    {
        $leaver = $this->createSeparatedEmployee('2091-06-30');

        $this->actAsHr()->postJson($this->buildFinalPayUrl($leaver), ['pay_date' => '2091-06-29'])->assertUnprocessable()
            ->assertJsonPath('errors.pay_date.0', StoreFinalPayRunRequest::BEFORE_SEPARATION_MESSAGE);

        $this->actAsHr()->postJson($this->buildFinalPayUrl($leaver), ['pay_date' => '2091-06-30'])->assertCreated()
            ->assertJsonPath('payroll_run.purpose', 'final_pay')->assertJsonPath('payroll_run.pay_date', '2091-06-30');
        $this->assertSame('2091-06-30', PayrollRun::sole()->data_through->toDateString());
        $this->assertSame([$leaver->id], PayrollRun::sole()->members()->pluck('employee_id')->all());
    }

    public function test_final_pay_collects_open_deferrals_and_settles_carried_days(): void
    {
        $this->travelToManila('2091-07-10 12:00:00');
        $leaver = $this->createSeparatedEmployee('2091-06-30');
        $this->createHalfYear($leaver);
        $earlierLine = $this->createLockedYearLine($leaver, ['pay_date' => '2091-05-10']);
        $deferredItem = PayrollRunItem::factory()->create([
            'payroll_run_line_id' => $earlierLine->id, 'kind' => PayrollRunItem::KIND_DEDUCTION, 'code' => 'OTHER_DEDUCTION', 'name' => 'Other deduction',
            'pay_item_type_id' => $this->findType('OTHER_DEDUCTION')->id, 'account_id' => $this->findType('OTHER_DEDUCTION')->account_id, 'taxable' => 'no', 'amount' => '0.00', 'deferred_amount' => '500.00',
        ]);
        $deferral = PayrollDeferral::create(['employee_id' => $leaver->id, 'payroll_run_item_id' => $deferredItem->id, 'amount' => '500.00']);
        $carriedDay = PayrollCarriedDay::create([
            'employee_id' => $leaver->id, 'date' => '2091-06-20', 'source_line_id' => $earlierLine->id, 'pay_basis' => 'monthly',
            'daily_rate' => '1200.0000', 'hourly_rate' => '150.0000', 'assumed_amount' => '0.00',
        ]);
        $summary = $this->actAsHr()->getJson($this->buildFinalPayUrl($leaver))->assertOk()->json('final_pay');
        $runId = $this->createFinalPayRun($leaver);

        $this->computeViaApi($runId)->assertOk();

        $run = PayrollRun::findOrFail($runId);
        $line = $this->findLine($run, $leaver);
        $this->assertSame(['500.00', 1], [$summary['open_deferral_total'], $summary['open_carried_days']]);
        $this->assertSame('2091-06-30', $run->data_through->toDateString());
        $this->assertSame(1, $line->carried_days);
        $this->assertSame('carry_over', $line->items->firstWhere('code', 'ABSENCES')->source);
        $this->assertSame(['deferred', '500.00'], [$line->items->firstWhere('code', 'OTHER_DEDUCTION')->source, $line->items->firstWhere('code', 'OTHER_DEDUCTION')->amount]);

        $this->approveRunViaApi($runId)->assertOk();

        $this->assertSame($line->id, $carriedDay->refresh()->settled_line_id);
        $this->assertSame($line->id, $deferral->refresh()->collected_line_id);
    }

    public function test_manual_earnings_and_clearance_deductions_ride_on_adjustments(): void
    {
        $leaver = $this->createSeparatedEmployee('2091-06-30');
        $runId = $this->createFinalPayRun($leaver);
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/adjustments', ['employee_id' => $leaver->id, 'pay_item_type_id' => $this->findType('HONORARIUM')->id, 'amount' => '1000.00', 'reason' => 'Separation pay'])->assertCreated();
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/adjustments', ['employee_id' => $leaver->id, 'pay_item_type_id' => $this->findType('OTHER_DEDUCTION')->id, 'amount' => '200.00', 'reason' => 'Unreturned equipment'])->assertCreated();

        $this->computeViaApi($runId)->assertOk();

        $line = $this->findLine(PayrollRun::findOrFail($runId), $leaver);
        $this->assertSame(['adjustment', 'adjustment'], $line->items->pluck('source')->all());
        $this->assertSame(['1000.00', '200.00', '800.00'], [$line->gross_pay, $line->deductions, $line->net_pay]);
    }

    public function test_missing_rate_blocks_leave_conversion(): void
    {
        $leaver = $this->createScheduledEmployee(['hire_date' => '2020-01-06']);
        $leaver->forceFill(['employment_status' => Employee::STATUS_SEPARATED, 'separation_date' => '2091-06-30', 'separation_reason' => 'Resigned'])->save();
        $this->addSilBalance($leaver, 2091, '5.00');
        $runId = $this->createFinalPayRun($leaver);

        $this->computeViaApi($runId)->assertOk();

        $line = $this->findLine(PayrollRun::findOrFail($runId), $leaver);
        $this->assertSame([true, ['missing_rate']], [$line->is_blocked, $line->blockers]);
        $this->approveRunViaApi($runId)->assertUnprocessable()->assertJsonPath('errors.run.0', PayrollRunApproval::BLOCKED_MESSAGE);
    }
}
