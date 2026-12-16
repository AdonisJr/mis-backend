<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeRecurringItem;
use App\Models\PayrollDeferral;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\StatutoryTableVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollRunOffCycleTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    /** @param list<array{string, string}> $adjustments pairs of pay item type code and amount, applied to every employee */
    private function runOffCycle(array $employees, array $adjustments): PayrollRun
    {
        $runId = $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'off_cycle', 'pay_date' => '2030-09-30', 'employee_ids' => array_map(fn (Employee $employee) => $employee->id, $employees)])
            ->assertCreated()->json('payroll_run.id');

        foreach ($employees as $employee) {
            foreach ($adjustments as [$code, $amount]) {
                $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/adjustments', ['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType($code)->id, 'amount' => $amount, 'reason' => 'Off-cycle'])->assertCreated();
            }
        }

        $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/compute')->assertOk();

        return PayrollRun::findOrFail($runId);
    }

    private function approveViaApi(PayrollRun $run): void
    {
        $this->actAsAdmin()->putJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/approve')->assertOk();
    }

    private function createApprovedFortnight(): Employee
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));
        $this->approveRun($this->computePeriod($this->createPeriod()));

        return $employee;
    }

    public function test_e14_the_honorarium_is_taxed_on_top_of_the_months_regular_pay(): void
    {
        $employee = $this->createApprovedFortnight();

        $run = $this->runOffCycle([$employee], [['HONORARIUM', '5000.00']]);

        $line = $this->findLine($run, $employee);
        $this->assertSame('916.65', $line->withholding_tax);
        $this->assertSame('4083.35', $line->net_pay);
        $this->assertSame('5000.00', $line->gross_pay);
        $this->assertSame('2030-09-30', $run->pay_date->toDateString());
        $this->assertSame('2030-09-01', $run->month_start->toDateString());
    }

    public function test_e14_without_a_regular_run_the_honorarium_is_untaxed(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');

        $run = $this->runOffCycle([$employee], [['HONORARIUM', '5000.00']]);

        $line = $this->findLine($run, $employee);
        $this->assertSame('0.00', $line->withholding_tax);
        $this->assertSame('5000.00', $line->net_pay);
    }

    public function test_a_second_off_cycle_run_in_the_month_builds_on_the_first(): void
    {
        $employee = $this->createApprovedFortnight();
        $firstRun = $this->runOffCycle([$employee], [['HONORARIUM', '5000.00']]);
        $this->approveViaApi($firstRun);

        $secondRun = $this->runOffCycle([$employee], [['HONORARIUM', '5000.00']]);

        $line = $this->findLine($secondRun, $employee);
        $this->assertSame('1000.00', $line->withholding_tax);
        $this->assertSame('4000.00', $line->net_pay);
    }

    public function test_an_off_cycle_line_has_no_recurring_loan_or_contribution_items(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        EmployeeRecurringItem::factory()->create(['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('CASH_ADVANCE')->id, 'amount' => '200.00', 'start_date' => '2020-01-01']);
        EmployeeLoan::factory()->create(['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('SSS_LOAN')->id, 'amortization' => '500.00', 'start_date' => '2020-01-01']);

        $run = $this->runOffCycle([$employee], [['HONORARIUM', '5000.00']]);

        $line = $this->findLine($run, $employee);
        $this->assertSame(['adjustment'], $line->items->pluck('source')->unique()->values()->all());
        $this->assertSame('0.00', $line->employee_shares);
        $this->assertSame('0.00', $line->employer_shares);
        $this->assertNull($line->sss_version_id);
    }

    public function test_approving_an_off_cycle_run_leaves_the_pay_periods_alone(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $period = $this->createPeriod();

        $run = $this->runOffCycle([$employee], [['HONORARIUM', '5000.00']]);
        $this->approveViaApi($run);

        $this->assertSame('open', $period->fresh()->status);
        $this->assertSame(0, DB::table('payroll_carried_days')->count());
        $this->assertNotNull($run->fresh()->run_number);
        $this->assertNull($run->fresh()->pay_period_id);
    }

    public function test_deductions_that_exceed_the_pay_are_deferred(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');

        $run = $this->runOffCycle([$employee], [['HONORARIUM', '100.00'], ['OTHER_DEDUCTION', '300.00']]);
        $this->approveViaApi($run);

        $line = $this->findLine($run, $employee);
        $this->assertSame('200.00', $line->deferred);
        $this->assertSame('0.00', $line->net_pay);
        $this->assertSame(1, PayrollDeferral::where('employee_id', $employee->id)->whereNull('collected_line_id')->count());
    }

    public function test_an_employee_who_was_not_picked_has_no_line(): void
    {
        $picked = $this->createPaidEmployee('monthly', '30000.00');
        $other = $this->createPaidEmployee('monthly', '20000.00');

        $run = $this->runOffCycle([$picked], [['HONORARIUM', '1000.00']]);

        $this->assertSame([$picked->id], PayrollRunLine::where('payroll_run_id', $run->id)->pluck('employee_id')->all());
        $this->assertNotContains($other->id, $run->lines()->pluck('employee_id')->all());
    }

    public function test_only_the_withholding_table_is_needed(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        StatutoryTableVersion::whereIn('agency', [StatutoryTableVersion::AGENCY_SSS, StatutoryTableVersion::AGENCY_PHILHEALTH, StatutoryTableVersion::AGENCY_PAGIBIG])->delete();

        $run = $this->runOffCycle([$employee], [['HONORARIUM', '5000.00']]);

        $this->assertSame('computed', $run->status);
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'regular', 'pay_period_id' => $this->createPeriod()->id])->assertCreated();
        $regularRun = PayrollRun::where('type', 'regular')->firstOrFail();
        $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$regularRun->id.'/compute')->assertUnprocessable()->assertJsonValidationErrors('statutory_tables');
    }
}
