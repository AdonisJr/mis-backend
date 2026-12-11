<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeDailyRecord;
use App\Models\Holiday;
use App\Models\PayPeriod;
use App\Models\PaySchedule;
use App\Models\TimeCorrection;
use App\Models\WorkSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithTimekeeping;
use Tests\TestCase;

class TimekeepingLockTest extends TestCase
{
    use InteractsWithTimekeeping;
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employee = $this->createScheduledEmployee();
    }

    /** @return array<string, mixed> */
    private function buildCorrectionPayload(Employee $employee, string $date): array
    {
        return ['employee_id' => $employee->id, 'date' => $date, 'time_in' => '07:30', 'reason' => 'Forgot to tap'];
    }

    private function readPeriodRecords(PayPeriod $period): array
    {
        $listResponse = $this->actAsHr()->getJson(self::DAILY_RECORDS_URL.'?pay_period_id='.$period->id)->assertOk();

        return collect($listResponse->json('employees.0.records'))->keyBy('date')->all();
    }

    public function test_records_of_a_period_in_payroll_stay_after_a_holiday_a_grace_change_and_a_new_tap(): void
    {
        $period = $this->createPeriod();
        $this->logTap($this->employee, '2030-09-03 07:50:00');
        $beforeLock = $this->readPeriodRecords($period);
        $period->forceFill(['status' => PayPeriod::STATUS_IN_PAYROLL])->save();

        WorkSchedule::findDefault()->update(['grace_minutes' => 30]);
        Holiday::factory()->create(['date' => '2030-09-04', 'type' => Holiday::TYPE_REGULAR]);
        $this->logTap($this->employee, '2030-09-05 07:30:00');
        $afterLock = $this->readPeriodRecords($period);

        $this->assertSame(array_map(fn (array $record) => [...$record, 'is_locked' => true], $beforeLock), $afterLock);
        $this->assertSame([20, 'absent', 'absent'], [$afterLock['2030-09-03']['late_minutes'], $afterLock['2030-09-04']['status'], $afterLock['2030-09-05']['status']]);
    }

    public function test_a_paid_period_locks_its_members_but_not_an_employee_on_another_pay_schedule(): void
    {
        $this->createPeriod(PayPeriod::STATUS_PAID);
        $otherEmployee = $this->createScheduledEmployee();
        $otherEmployee->payScheduleAssignments()->update(['pay_schedule_id' => PaySchedule::factory()->weekly()->create()->id]);

        $this->actAsHr()->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload($this->employee, '2030-09-03'))->assertUnprocessable();
        $this->actAsHr()->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload($otherEmployee, '2030-09-03'))->assertCreated();
    }

    public function test_creating_a_correction_for_a_locked_date_is_refused_with_the_lock_message(): void
    {
        $this->createPeriod(PayPeriod::STATUS_IN_PAYROLL);

        $this->actAsHr()->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload($this->employee, '2030-09-03'))
            ->assertUnprocessable()
            ->assertExactJson(['message' => Employee::TIMEKEEPING_LOCKED_MESSAGE]);
        $this->actAsHr()->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload($this->employee, '2030-09-16'))->assertCreated();

        $this->assertSame(1, TimeCorrection::count());
    }

    public function test_a_pending_correction_cannot_be_approved_or_rejected_after_the_lock(): void
    {
        $period = $this->createPeriod();
        $firstId = $this->actAsHr()->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload($this->employee, '2030-09-03'))->assertCreated()->json('time_correction.id');
        $secondId = $this->actAsHr()->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload($this->employee, '2030-09-04'))->assertCreated()->json('time_correction.id');
        $period->forceFill(['status' => PayPeriod::STATUS_IN_PAYROLL])->save();

        $this->actAsAdmin()->putJson(self::TIME_CORRECTIONS_URL.'/'.$firstId.'/approve')->assertUnprocessable()->assertExactJson(['message' => Employee::TIMEKEEPING_LOCKED_MESSAGE]);
        $this->actAsAdmin()->putJson(self::TIME_CORRECTIONS_URL.'/'.$secondId.'/reject')->assertUnprocessable()->assertExactJson(['message' => Employee::TIMEKEEPING_LOCKED_MESSAGE]);

        $this->assertSame([TimeCorrection::STATUS_PENDING, TimeCorrection::STATUS_PENDING], TimeCorrection::orderBy('id')->pluck('status')->all());
    }

    public function test_overtime_for_a_locked_date_cannot_be_created_or_approved(): void
    {
        $period = $this->createPeriod();
        $overtimeId = $this->actAsHr()->postJson(self::OVERTIME_REQUESTS_URL, ['employee_id' => $this->employee->id, 'date' => '2030-09-03', 'hours' => '1.5', 'reason' => 'Inventory'])->assertCreated()->json('overtime_request.id');
        $period->forceFill(['status' => PayPeriod::STATUS_IN_PAYROLL])->save();

        $this->actAsHr()->postJson(self::OVERTIME_REQUESTS_URL, ['employee_id' => $this->employee->id, 'date' => '2030-09-04', 'hours' => '1', 'reason' => 'Inventory'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => Employee::TIMEKEEPING_LOCKED_MESSAGE]);
        $this->actAsAdmin()->putJson(self::OVERTIME_REQUESTS_URL.'/'.$overtimeId.'/approve')->assertUnprocessable()->assertExactJson(['message' => Employee::TIMEKEEPING_LOCKED_MESSAGE]);
    }

    public function test_a_mid_period_pay_schedule_switch_follows_the_membership_on_the_period_start(): void
    {
        $this->createPeriod(PayPeriod::STATUS_IN_PAYROLL);
        $this->employee->payScheduleAssignments()->create(['pay_schedule_id' => PaySchedule::factory()->weekly()->create()->id, 'effective_from' => '2030-09-08']);

        // the default schedule was in force on 2030-09-01, so the whole period stays locked after the switch
        $this->actAsHr()->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload($this->employee, '2030-09-10'))->assertUnprocessable();
        $this->assertTrue($this->employee->isTimekeepingLockedOn(now()->setDate(2030, 9, 10)));
    }

    public function test_a_locked_summary_serves_the_stored_figures(): void
    {
        $period = $this->createPeriod();
        $this->logTap($this->employee, '2030-09-03 07:50:00');
        $this->logTap($this->employee, '2030-09-03 16:30:00');
        $openRows = $this->actAsHr()->getJson('/api/mis/hr/pay-periods/'.$period->id.'/timekeeping-summary')->assertOk()->json('rows');
        $period->forceFill(['status' => PayPeriod::STATUS_IN_PAYROLL])->save();

        WorkSchedule::findDefault()->update(['grace_minutes' => 30]);
        $lockedResponse = $this->actAsHr()->getJson('/api/mis/hr/pay-periods/'.$period->id.'/timekeeping-summary')->assertOk();

        $this->assertSame(20, $openRows[0]['late_minutes']);
        $this->assertSame(array_map(fn (array $row) => [...$row, 'is_locked' => true], $openRows), $lockedResponse->json('rows'));
        $this->assertTrue($lockedResponse->json('is_locked'));
    }

    public function test_a_lock_before_the_end_date_still_builds_the_later_dates_once_they_have_ended(): void
    {
        $period = $this->createPeriod(PayPeriod::STATUS_IN_PAYROLL);
        $this->travelToManila('2030-09-10 12:00:00');

        $midPeriodRecords = $this->readPeriodRecords($period);
        $this->assertSame(10, count($midPeriodRecords));

        $this->travelToManila('2030-09-20 12:00:00');
        $finalRecords = $this->readPeriodRecords($period);

        $this->assertCount(15, $finalRecords);
        $this->assertSame([true], array_values(array_unique(array_column($finalRecords, 'is_locked'))));
        $this->assertSame('rest_day', $finalRecords['2030-09-15']['status']);
    }

    public function test_a_locked_row_built_on_the_day_itself_is_rebuilt_the_next_day_but_a_final_one_is_not(): void
    {
        $period = $this->createPeriod(PayPeriod::STATUS_IN_PAYROLL);
        $this->travelToManila('2030-09-10 12:00:00');
        $this->logTap($this->employee, '2030-09-09 07:50:00');
        $this->logTap($this->employee, '2030-09-10 07:30:00');
        $this->readPeriodRecords($period);

        $this->logTap($this->employee, '2030-09-10 16:30:00');
        $this->travelToManila('2030-09-11 12:00:00');
        WorkSchedule::findDefault()->update(['grace_minutes' => 30]);
        $nextDayRecords = $this->readPeriodRecords($period);

        $this->assertSame('16:30:00', $nextDayRecords['2030-09-10']['last_out']);
        $this->assertSame(20, $nextDayRecords['2030-09-09']['late_minutes']);
        $this->assertSame(1, EmployeeDailyRecord::where('employee_id', $this->employee->id)->whereDate('date', '2030-09-09')->count());
    }
}
