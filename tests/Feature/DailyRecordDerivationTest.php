<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeDailyRecord;
use App\Models\EmployeeTimeLog;
use App\Models\Holiday;
use App\Models\OvertimeRequest;
use App\Models\TimeCorrection;
use App\Models\WorkSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithTimekeeping;
use Tests\TestCase;

class DailyRecordDerivationTest extends TestCase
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

    /** @return array<string, array<string, mixed>> the employee's records keyed by date */
    private function readRecords(string $dateFrom, string $dateTo, ?Employee $employee = null): array
    {
        $employee ??= $this->employee;
        $listResponse = $this->withToken($this->hrToken)
            ->getJson(self::DAILY_RECORDS_URL.'?date_from='.$dateFrom.'&date_to='.$dateTo.'&employee_id='.$employee->id)
            ->assertOk();

        return collect($listResponse->json('employees.0.records', []))->keyBy('date')->all();
    }

    private function logDirectedTap(string $manilaDateTime, string $direction): void
    {
        $this->employee->timeLogs()->create(['date' => substr($manilaDateTime, 0, 10), 'scanned_at' => $manilaDateTime, 'direction' => $direction]);
    }

    /** @param list<string> $times */
    private function logDay(string $date, array $times): void
    {
        foreach ($times as $time) {
            $this->logTap($this->employee, $date.' '.$time);
        }
    }

    public function test_an_on_time_day_has_every_minute_figure_at_zero(): void
    {
        $this->logDay('2030-09-02', ['07:30:00', '16:30:00']);

        $record = $this->readRecord($this->employee, '2030-09-02');

        $this->assertSame(self::DAILY_RECORD_KEYS, array_keys($record));
        $this->assertSame(['present', '07:30:00', '16:30:00', '07:30', '16:30', 0, 0, 0, false, false, false, false], [
            $record['status'], $record['first_in'], $record['last_out'], $record['scheduled_start'], $record['scheduled_end'],
            $record['late_minutes'], $record['undertime_minutes'], $record['overtime_minutes'],
            $record['is_missing_out'], $record['is_early_in'], $record['is_cross_midnight'], $record['is_corrected'],
        ]);
    }

    public function test_late_starts_after_the_grace_boundary(): void
    {
        $this->logDay('2030-09-02', ['07:45:59', '16:30:00']);
        $this->logDay('2030-09-03', ['07:46:00', '16:30:00']);

        $records = $this->readRecords('2030-09-02', '2030-09-03');

        $this->assertSame([0, 16], [$records['2030-09-02']['late_minutes'], $records['2030-09-03']['late_minutes']]);
    }

    public function test_an_early_in_is_flagged_without_late_or_overtime(): void
    {
        $this->logDay('2030-09-02', ['07:10:00', '16:30:00']);

        $record = $this->readRecord($this->employee, '2030-09-02');

        $this->assertSame([true, 0, 0], [$record['is_early_in'], $record['late_minutes'], $record['overtime_minutes']]);
    }

    public function test_undertime_counts_whole_minutes_before_the_scheduled_end(): void
    {
        $this->logDay('2030-09-02', ['07:30:00', '16:00:00']);
        $this->logDay('2030-09-03', ['07:30:00', '16:29:00']);
        $this->logDay('2030-09-04', ['07:30:00', '16:30:00']);

        $records = $this->readRecords('2030-09-02', '2030-09-04');

        $this->assertSame([30, 1, 0], [$records['2030-09-02']['undertime_minutes'], $records['2030-09-03']['undertime_minutes'], $records['2030-09-04']['undertime_minutes']]);
    }

    public function test_a_workday_without_taps_is_absent_with_its_scheduled_times(): void
    {
        $record = $this->readRecord($this->employee, '2030-09-02');

        $this->assertSame(['absent', null, null, '07:30', '16:30', 0, 0, 0], [
            $record['status'], $record['first_in'], $record['last_out'], $record['scheduled_start'], $record['scheduled_end'],
            $record['late_minutes'], $record['undertime_minutes'], $record['overtime_minutes'],
        ]);
    }

    public function test_weekend_days_are_rest_days_and_a_tapped_saturday_keeps_its_times(): void
    {
        $this->logDay('2030-09-07', ['10:00:00', '12:00:00']);

        $records = $this->readRecords('2030-09-07', '2030-09-08');

        $this->assertSame(['rest_day', '10:00:00', '12:00:00', null], [$records['2030-09-07']['status'], $records['2030-09-07']['first_in'], $records['2030-09-07']['last_out'], $records['2030-09-07']['scheduled_start']]);
        $this->assertSame(['rest_day', null], [$records['2030-09-08']['status'], $records['2030-09-08']['first_in']]);
    }

    public function test_a_pay_holiday_is_a_holiday_but_a_special_working_day_is_a_workday(): void
    {
        Holiday::factory()->create(['date' => '2030-09-02', 'type' => Holiday::TYPE_REGULAR]);
        Holiday::factory()->create(['date' => '2030-09-03', 'type' => Holiday::TYPE_SPECIAL_WORKING]);

        $records = $this->readRecords('2030-09-02', '2030-09-03');

        $this->assertSame(['holiday', 'absent'], [$records['2030-09-02']['status'], $records['2030-09-03']['status']]);
    }

    public function test_a_missing_out_is_flagged_and_counts_no_undertime(): void
    {
        $this->logDay('2030-09-02', ['07:30:00']);

        $record = $this->readRecord($this->employee, '2030-09-02');

        $this->assertSame([true, null, 0, 0], [$record['is_missing_out'], $record['last_out'], $record['undertime_minutes'], $record['overtime_minutes']]);
    }

    public function test_a_lone_carry_over_out_marks_the_night_as_cross_midnight_and_leaves_the_next_day_absent(): void
    {
        $this->logDirectedTap('2030-09-02 18:00:00', EmployeeTimeLog::DIRECTION_IN);
        $this->logDirectedTap('2030-09-03 02:00:00', EmployeeTimeLog::DIRECTION_OUT);

        $records = $this->readRecords('2030-09-02', '2030-09-03');

        $this->assertSame([true, true], [$records['2030-09-02']['is_missing_out'], $records['2030-09-02']['is_cross_midnight']]);
        $this->assertSame(['absent', null, null], [$records['2030-09-03']['status'], $records['2030-09-03']['first_in'], $records['2030-09-03']['last_out']]);
    }

    public function test_a_carry_over_out_followed_by_a_normal_day_derives_that_day_from_its_own_taps(): void
    {
        $this->logDirectedTap('2030-09-02 18:00:00', EmployeeTimeLog::DIRECTION_IN);
        $this->logDirectedTap('2030-09-03 02:00:00', EmployeeTimeLog::DIRECTION_OUT);
        $this->logDirectedTap('2030-09-03 07:30:00', EmployeeTimeLog::DIRECTION_IN);
        $this->logDirectedTap('2030-09-03 16:30:00', EmployeeTimeLog::DIRECTION_OUT);

        $records = $this->readRecords('2030-09-02', '2030-09-03');

        $this->assertSame([true, true], [$records['2030-09-02']['is_missing_out'], $records['2030-09-02']['is_cross_midnight']]);
        $this->assertSame(['present', '07:30:00', '16:30:00', 0, false], [
            $records['2030-09-03']['status'], $records['2030-09-03']['first_in'], $records['2030-09-03']['last_out'],
            $records['2030-09-03']['undertime_minutes'], $records['2030-09-03']['is_early_in'],
        ]);
    }

    public function test_a_forgotten_out_before_a_normal_next_day_is_not_cross_midnight(): void
    {
        $this->logDay('2030-09-02', ['07:30:00']);
        $this->logDay('2030-09-03', ['07:30:00', '16:30:00']);

        $records = $this->readRecords('2030-09-02', '2030-09-03');

        $this->assertSame([true, false], [$records['2030-09-02']['is_missing_out'], $records['2030-09-02']['is_cross_midnight']]);
        $this->assertSame(['present', false, 0], [$records['2030-09-03']['status'], $records['2030-09-03']['is_missing_out'], $records['2030-09-03']['undertime_minutes']]);
    }

    public function test_today_with_an_in_tap_only_is_never_a_missing_out(): void
    {
        $this->logDay('2030-09-20', ['07:30:00']);

        $record = $this->readRecord($this->employee, '2030-09-20');

        $this->assertSame(['present', false], [$record['status'], $record['is_missing_out']]);
    }

    public function test_a_stored_row_and_the_builder_upsert_on_the_same_date_leave_one_row(): void
    {
        EmployeeDailyRecord::factory()->create(['employee_id' => $this->employee->id, 'date' => '2030-09-02', 'status' => EmployeeDailyRecord::STATUS_PRESENT]);

        $record = $this->readRecord($this->employee, '2030-09-02');

        $this->assertSame('absent', $record['status']);
        $this->assertSame(1, EmployeeDailyRecord::where('employee_id', $this->employee->id)->count());
        $this->assertSame('2030-09-02', EmployeeDailyRecord::where('employee_id', $this->employee->id)->firstOrFail()->date);
    }

    public function test_approved_overtime_is_capped_by_the_actual_minutes_after_the_scheduled_end(): void
    {
        foreach (['2030-09-02' => ['1.00', 'approved'], '2030-09-03' => ['3.00', 'approved'], '2030-09-04' => ['1.00', 'pending']] as $date => [$hours, $status]) {
            $this->logDay($date, ['07:30:00', '18:00:00']);
            $overtimeRequest = OvertimeRequest::factory()->create(['employee_id' => $this->employee->id, 'date' => $date, 'hours' => $hours]);

            if ($status === 'approved') {
                $overtimeRequest->forceFill(['status' => OvertimeRequest::STATUS_APPROVED])->save();
            }
        }

        $records = $this->readRecords('2030-09-02', '2030-09-04');

        $this->assertSame([60, 90, 0], [$records['2030-09-02']['overtime_minutes'], $records['2030-09-03']['overtime_minutes'], $records['2030-09-04']['overtime_minutes']]);
    }

    public function test_rest_day_and_holiday_overtime_use_the_whole_worked_span(): void
    {
        Holiday::factory()->create(['date' => '2030-09-03', 'type' => Holiday::TYPE_REGULAR]);
        $this->logDay('2030-09-07', ['08:00:00', '12:00:00']);
        $this->logDay('2030-09-03', ['09:00:00', '11:00:00']);
        OvertimeRequest::factory()->approved()->create(['employee_id' => $this->employee->id, 'date' => '2030-09-07', 'hours' => '5.00']);
        OvertimeRequest::factory()->approved()->create(['employee_id' => $this->employee->id, 'date' => '2030-09-03', 'hours' => '1.00']);

        $records = $this->readRecords('2030-09-03', '2030-09-07');

        $this->assertSame([240, 60], [$records['2030-09-07']['overtime_minutes'], $records['2030-09-03']['overtime_minutes']]);
    }

    public function test_the_latest_approved_correction_overrides_the_taps_while_pending_and_rejected_are_ignored(): void
    {
        $this->logDay('2030-09-02', ['08:00:00', '16:30:00']);
        TimeCorrection::factory()->approved()->create(['employee_id' => $this->employee->id, 'date' => '2030-09-02', 'time_in' => '07:30:00', 'time_out' => null, 'decided_at' => '2030-09-03 09:00:00']);
        TimeCorrection::factory()->approved()->create(['employee_id' => $this->employee->id, 'date' => '2030-09-02', 'time_in' => '07:20:00', 'time_out' => null, 'decided_at' => '2030-09-04 09:00:00']);
        TimeCorrection::factory()->rejected()->create(['employee_id' => $this->employee->id, 'date' => '2030-09-02', 'time_in' => '06:00:00', 'time_out' => null]);
        TimeCorrection::factory()->create(['employee_id' => $this->employee->id, 'date' => '2030-09-02', 'time_in' => '05:00:00', 'time_out' => null]);

        $record = $this->readRecord($this->employee, '2030-09-02');

        $this->assertSame(['07:20:00', '16:30:00', true, 0], [$record['first_in'], $record['last_out'], $record['is_corrected'], $record['late_minutes']]);
    }

    public function test_nothing_is_built_before_the_first_assignment_after_separation_or_after_today(): void
    {
        $this->employee->workScheduleAssignments()->update(['effective_from' => '2030-09-05']);
        $this->employee->forceFill(['employment_status' => Employee::STATUS_SEPARATED, 'separation_date' => '2030-09-10'])->save();

        $records = $this->readRecords('2030-09-01', '2030-09-30');

        $this->assertSame(['2030-09-05', '2030-09-06', '2030-09-07', '2030-09-08', '2030-09-09', '2030-09-10'], array_keys($records));
        $this->assertNotContains(EmployeeDailyRecord::STATUS_ON_LEAVE, array_column($records, 'status'));
        $this->assertSame([], $this->readRecords('2030-10-01', '2030-10-05'));
        $this->assertSame(6, EmployeeDailyRecord::where('employee_id', $this->employee->id)->count());
    }

    public function test_the_next_read_reflects_a_grace_change_a_new_holiday_and_an_approval(): void
    {
        $this->logDay('2030-09-02', ['07:50:00', '18:00:00']);
        $this->logDay('2030-09-03', ['07:30:00', '16:30:00']);

        $firstRecord = $this->readRecord($this->employee, '2030-09-02');
        $this->assertSame([20, 0], [$firstRecord['late_minutes'], $firstRecord['overtime_minutes']]);

        WorkSchedule::findDefault()->update(['grace_minutes' => 25]);
        Holiday::factory()->create(['date' => '2030-09-03', 'type' => Holiday::TYPE_SPECIAL_NON_WORKING]);
        OvertimeRequest::factory()->approved()->create(['employee_id' => $this->employee->id, 'date' => '2030-09-02', 'hours' => '1.00']);

        $records = $this->readRecords('2030-09-02', '2030-09-03');

        $this->assertSame([0, 60, 'holiday'], [$records['2030-09-02']['late_minutes'], $records['2030-09-02']['overtime_minutes'], $records['2030-09-03']['status']]);
    }

    public function test_a_mid_period_switch_to_an_eight_oclock_schedule_changes_the_measure_from_its_effective_date(): void
    {
        $eightOclockSchedule = WorkSchedule::factory()->create();
        $this->employee->workScheduleAssignments()->create(['work_schedule_id' => $eightOclockSchedule->id, 'effective_from' => '2030-09-09']);
        $this->logDay('2030-09-06', ['07:40:00', '16:30:00']);
        $this->logDay('2030-09-09', ['08:20:00', '17:00:00']);

        $records = $this->readRecords('2030-09-06', '2030-09-09');

        $this->assertSame(['07:30', 0, true], [$records['2030-09-06']['scheduled_start'], $records['2030-09-06']['late_minutes'], $records['2030-09-06']['first_in'] === '07:40:00']);
        $this->assertSame(['08:00', 20, 0], [$records['2030-09-09']['scheduled_start'], $records['2030-09-09']['late_minutes'], $records['2030-09-09']['undertime_minutes']]);
    }
}
