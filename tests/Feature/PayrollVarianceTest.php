<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayPeriod;
use App\Models\PayrollRun;
use App\Models\PaySchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollVarianceTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function createPeriodOf(string $start, string $end, int $cutoffIndex): PayPeriod
    {
        return PayPeriod::factory()->create([
            'pay_schedule_id' => PaySchedule::findDefault()->id, 'start_date' => $start, 'end_date' => $end, 'pay_date' => $end, 'cutoff_index' => $cutoffIndex,
        ]);
    }

    /** @return array<string, mixed> the line of an employee in the run detail */
    private function readLine(PayrollRun $run, Employee $employee): array
    {
        $lines = $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id)->assertOk()->json('payroll_run.lines');

        return collect($lines)->firstWhere('employee.id', $employee->id);
    }

    // a daily 500 employee on a card with ten full days in the first fortnight: net 5000.00, no tax and no shares
    private function createSteadyEmployee(): Employee
    {
        $employee = $this->createPaidEmployee('daily', '500.00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));
        $this->approveRun($this->computePeriod($this->createPeriod()));

        return $employee;
    }

    private function computeOctober(Employee $employee, string $adjustment): PayrollRun
    {
        $run = $this->createRegularRun($this->createPeriodOf('2030-10-01', '2030-10-15', 1));
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/adjustments', ['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('HONORARIUM')->id, 'amount' => $adjustment, 'reason' => 'Test'])->assertCreated();

        return $this->computeRun($run);
    }

    public function test_the_comparison_uses_the_last_run_of_the_same_cutoff(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00', ['rfid' => null]);
        $firstRun = $this->approveRun($this->computePeriod($this->createPeriod()));
        $secondRun = $this->approveRun($this->computePeriod($this->createSecondPeriod()));
        $octoberRun = $this->computePeriod($this->createPeriodOf('2030-10-01', '2030-10-15', 1));

        $line = $this->readLine($octoberRun, $employee);

        $this->assertSame($this->findLine($firstRun, $employee)->net_pay, $line['previous_net_pay']);
        $this->assertNotSame($this->findLine($secondRun, $employee)->net_pay, $line['previous_net_pay']);
    }

    public function test_a_change_of_exactly_twenty_percent_is_not_flagged(): void
    {
        $employee = $this->createSteadyEmployee();

        $run = $this->computeOctober($employee, '500.00');

        $line = $this->readLine($run, $employee);
        $this->assertSame('5000.00', $line['previous_net_pay']);
        $this->assertSame('6000.00', $line['net_pay']);
        $this->assertSame('20.00', $line['net_change_percent']);
        $this->assertNotContains('net_change', $line['flags']);
    }

    public function test_a_change_above_twenty_percent_is_flagged_either_way(): void
    {
        $riser = $this->createPaidEmployee('daily', '500.00');
        $faller = $this->createPaidEmployee('daily', '500.00');
        $this->logFullDays($riser, $this->listWeekdays('2030-09-02', '2030-09-13'));
        $this->logFullDays($faller, $this->listWeekdays('2030-09-02', '2030-09-13'));
        $this->approveRun($this->computePeriod($this->createPeriod()));
        $run = $this->createRegularRun($this->createPeriodOf('2030-10-01', '2030-10-15', 1));
        $adjustUrl = self::PAYROLL_RUNS_URL.'/'.$run->id.'/adjustments';
        $this->actAsHr()->postJson($adjustUrl, ['employee_id' => $riser->id, 'pay_item_type_id' => $this->findType('HONORARIUM')->id, 'amount' => '505.00', 'reason' => 'Test'])->assertCreated();
        $this->actAsHr()->postJson($adjustUrl, ['employee_id' => $faller->id, 'pay_item_type_id' => $this->findType('OTHER_DEDUCTION')->id, 'amount' => '1600.00', 'reason' => 'Test'])->assertCreated();
        $this->computeRun($run);

        $riseLine = $this->readLine($run, $riser);
        $fallLine = $this->readLine($run, $faller);

        $this->assertSame('20.10', $riseLine['net_change_percent']);
        $this->assertContains('net_change', $riseLine['flags']);
        $this->assertSame('-22.00', $fallLine['net_change_percent']);
        $this->assertContains('net_change', $fallLine['flags']);
    }

    public function test_an_employee_without_a_previous_line_is_new(): void
    {
        $this->createSteadyEmployee();
        $newcomer = $this->createPaidEmployee('daily', '500.00', ['rfid' => null]);

        $run = $this->computePeriod($this->createPeriodOf('2030-10-01', '2030-10-15', 1));

        $line = $this->readLine($run, $newcomer);
        $this->assertContains('new_employee', $line['flags']);
        $this->assertNull($line['previous_net_pay']);
        $this->assertNull($line['net_change_percent']);
    }

    public function test_an_employee_of_the_last_run_who_has_no_line_here_is_listed_as_missing(): void
    {
        $leaver = $this->createSteadyEmployee();
        $stayer = $this->createPaidEmployee('daily', '500.00', ['rfid' => null]);
        $run = $this->createRegularRun($this->createPeriodOf('2030-10-01', '2030-10-15', 1));
        $run->members()->create(['employee_id' => $leaver->id, 'is_excluded' => true, 'exclusion_reason' => 'On leave', 'excluded_by' => $this->findPreparer()->id]);
        $this->computeRun($run);

        $missing = $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id)->assertOk()->json('payroll_run.missing_employees');

        $this->assertSame([$leaver->id], array_column(array_column($missing, 'employee'), 'id'));
        $this->assertSame('5000.00', $missing[0]['previous_net_pay']);
        $this->assertNotContains($stayer->id, array_column(array_column($missing, 'employee'), 'id'));
    }

    public function test_the_first_run_of_a_cutoff_has_no_comparison(): void
    {
        $employee = $this->createPaidEmployee('daily', '500.00', ['rfid' => null]);
        $run = $this->computePeriod($this->createPeriod());

        $line = $this->readLine($run, $employee);

        $this->assertNull($line['previous_net_pay']);
        $this->assertNull($line['net_change_percent']);
        $this->assertNotContains('net_change', $line['flags']);
        $this->assertNotContains('new_employee', $line['flags']);
        $this->assertSame([], $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id)->json('payroll_run.missing_employees'));
    }

    public function test_an_employee_excluded_last_time_is_compared_with_the_run_before(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00', ['rfid' => null]);
        $companion = $this->createPaidEmployee('monthly', '20000.00', ['rfid' => null]);
        $augustRun = $this->approveRun($this->computePeriod($this->createPeriodOf('2030-08-01', '2030-08-15', 1)));
        $septemberRun = $this->createRegularRun($this->createPeriod());
        $septemberRun->members()->create(['employee_id' => $employee->id, 'is_excluded' => true, 'exclusion_reason' => 'On hold', 'excluded_by' => $this->findPreparer()->id]);
        $this->approveRun($this->computeRun($septemberRun));
        $octoberRun = $this->computePeriod($this->createPeriodOf('2030-10-01', '2030-10-15', 1));

        $line = $this->readLine($octoberRun, $employee);

        $this->assertSame($this->findLine($augustRun, $employee)->net_pay, $line['previous_net_pay']);
        $this->assertNotContains('new_employee', $line['flags']);
        $this->assertSame($this->findLine($augustRun, $companion)->net_pay, $this->readLine($octoberRun, $companion)['previous_net_pay']);
    }
}
