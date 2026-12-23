<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayPeriod;
use App\Models\PaySchedule;
use App\Models\WorkSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollMembershipTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    // hired on a Monday inside the first fortnight, so the first pay schedule assignment starts after the period start
    private function createMidPeriodHire(string $hireDate): Employee
    {
        $employee = Employee::factory()->create(['hire_date' => $hireDate, 'pay_basis' => 'monthly']);
        $employee->workScheduleAssignments()->create(['work_schedule_id' => WorkSchedule::findDefault()->id, 'effective_from' => $hireDate]);
        $employee->payScheduleAssignments()->create(['pay_schedule_id' => PaySchedule::findDefault()->id, 'effective_from' => $hireDate]);
        $employee->rateChanges()->create(['pay_basis' => 'monthly', 'rate' => '30000.00', 'effective_date' => $hireDate, 'reason' => 'Hire', 'recorded_by_user_id' => $this->findPreparer()->id]);

        return $employee;
    }

    public function test_an_employee_hired_in_the_period_is_in_the_run(): void
    {
        $period = $this->createPeriod();
        $hire = $this->createMidPeriodHire('2030-09-09');

        $run = $this->computePeriod($period);

        $this->assertSame([$hire->id], $run->lines()->pluck('employee_id')->all());
        $this->assertSame([$hire->id], $period->findMemberEmployeeIds());
    }

    public function test_an_employee_hired_in_the_period_is_in_the_timekeeping_summary(): void
    {
        $period = $this->createPeriod();
        $hire = $this->createMidPeriodHire('2030-09-09');

        $rows = $this->actAsHr()->getJson(self::HR_URL.'/pay-periods/'.$period->id.'/timekeeping-summary')->assertOk()->json('rows');

        $this->assertSame([$hire->id], array_column(array_column($rows, 'employee'), 'id'));
    }

    public function test_an_employee_hired_in_the_period_is_covered_by_the_timekeeping_lock(): void
    {
        $period = $this->createPeriod(PayPeriod::STATUS_IN_PAYROLL);
        $hire = $this->createMidPeriodHire('2030-09-09');

        $this->assertSame([$hire->id], $period->findMemberEmployeeIds());
        $this->assertTrue($hire->isTimekeepingLockedOn(CarbonImmutable::parse('2030-09-10')));
    }

    public function test_a_second_assignment_inside_the_period_does_not_move_the_employee(): void
    {
        $period = $this->createPeriod(PayPeriod::STATUS_IN_PAYROLL);
        $weeklySchedule = PaySchedule::factory()->weekly()->create();
        $employee = $this->createMidPeriodHire('2030-09-03');
        $employee->payScheduleAssignments()->create(['pay_schedule_id' => $weeklySchedule->id, 'effective_from' => '2030-09-10']);
        $weeklyPeriod = PayPeriod::factory()->create(['pay_schedule_id' => $weeklySchedule->id, 'start_date' => '2030-09-09', 'end_date' => '2030-09-15', 'pay_date' => '2030-09-15', 'cutoff_index' => 1]);

        $this->assertSame([$employee->id], $period->findMemberEmployeeIds());
        $this->assertSame([], $weeklyPeriod->findMemberEmployeeIds());
        $this->assertTrue($employee->isTimekeepingLockedOn(CarbonImmutable::parse('2030-09-05')));
    }

    public function test_an_employee_hired_after_the_period_ends_is_skipped(): void
    {
        $period = $this->createPeriod();
        $this->createMidPeriodHire('2030-09-17');
        $present = $this->createPaidEmployee('monthly', '30000.00');

        $run = $this->computePeriod($period);

        $this->assertSame([$present->id], $run->lines()->pluck('employee_id')->all());
        $this->assertSame([$present->id], $period->findMemberEmployeeIds());
    }
}
