<?php

namespace Tests\Feature;

use App\Http\Controllers\AttendanceController;
use App\Http\Requests\RecordAttendanceScanRequest;
use App\Models\Employee;
use App\Models\EmployeeTimeLog;
use App\Models\Holiday;
use App\Models\SchoolYear;
use App\Models\StudentAttendance;
use App\Notifications\AttendanceScanNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithTimekeeping;
use Tests\TestCase;

class EmployeeScanTest extends TestCase
{
    use InteractsWithTimekeeping;
    use RefreshDatabase;

    private const EMPLOYEE_UID = '04:A1:B2:C3:D4';

    private const OTHER_UID = '04:A1:B2:C3:D5';

    private const SCAN_KEYS = ['id', 'date', 'scanned_at', 'direction'];

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employee = $this->createScheduledEmployee(['rfid' => self::EMPLOYEE_UID, 'first_name' => 'Lorna', 'last_name' => 'Reyes']);
    }

    private function tapAt(string $manilaDateTime, string $uid = self::EMPLOYEE_UID): TestResponse
    {
        $this->travelToManila($manilaDateTime);

        return $this->postScan(['rfid' => $uid])->assertOk();
    }

    public function test_employee_tap_returns_the_exact_keys_and_logs_one_in_without_touching_student_tables(): void
    {
        $tapResponse = $this->tapAt('2030-09-02 07:00:00');

        $this->assertSame(['student', 'attendance', 'scan'], array_keys($tapResponse->json()));
        $this->assertSame(['first_name', 'last_name'], array_keys($tapResponse->json('student')));
        $this->assertSame(['date', 'status'], array_keys($tapResponse->json('attendance')));
        $this->assertSame(self::SCAN_KEYS, array_keys($tapResponse->json('scan')));
        $tapResponse->assertJsonPath('student.first_name', 'Lorna')
            ->assertJsonPath('student.last_name', 'Reyes')
            ->assertJsonPath('attendance.date', '2030-09-02')
            ->assertJsonPath('attendance.status', StudentAttendance::STATUS_PRESENT)
            ->assertJsonPath('scan.direction', EmployeeTimeLog::DIRECTION_IN);
        $this->assertSame(1, EmployeeTimeLog::count());
        $this->assertSame(0, StudentAttendance::count());
    }

    public function test_three_taps_a_minute_apart_alternate_in_out_in(): void
    {
        $directions = [];

        foreach (['2030-09-02 07:00:00', '2030-09-02 07:01:01', '2030-09-02 07:02:02'] as $manilaDateTime) {
            $directions[] = $this->tapAt($manilaDateTime)->json('scan.direction');
        }

        $this->assertSame(['in', 'out', 'in'], $directions);
        $this->assertSame(3, $this->employee->timeLogs()->count());
    }

    public function test_a_tap_inside_the_debounce_window_is_not_logged_and_one_at_the_limit_is(): void
    {
        $this->tapAt('2030-09-02 07:00:00')->assertJsonPath('scan.direction', 'in');

        $this->tapAt('2030-09-02 07:00:59')->assertJsonPath('scan', null)->assertJsonPath('attendance.status', StudentAttendance::STATUS_PRESENT);
        $this->assertSame(1, $this->employee->timeLogs()->count());

        $this->tapAt('2030-09-02 07:01:00')->assertJsonPath('scan.direction', 'out');
        $this->assertSame(2, $this->employee->timeLogs()->count());
    }

    public function test_an_employee_tap_needs_no_active_school_year_but_an_unknown_card_still_does(): void
    {
        $this->assertSame(0, SchoolYear::count());

        $this->tapAt('2030-09-02 07:00:00');

        $this->postScan(['rfid' => self::OTHER_UID])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([RecordAttendanceScanRequest::NO_ACTIVE_YEAR_KEY]);
    }

    public function test_an_employee_tap_sends_no_notification(): void
    {
        Notification::fake();

        $this->tapAt('2030-09-02 07:00:00');
        $this->tapAt('2030-09-02 16:30:00');

        Notification::assertNothingSent();
        Notification::assertNotSentTo($this->employee, AttendanceScanNotification::class);
    }

    public function test_late_is_decided_by_the_first_in_against_start_plus_grace_and_an_out_keeps_it(): void
    {
        $this->createScheduledEmployee(['rfid' => self::OTHER_UID]);

        $this->tapAt('2030-09-02 07:45:59')->assertJsonPath('attendance.status', StudentAttendance::STATUS_PRESENT);
        $this->tapAt('2030-09-02 07:46:00', self::OTHER_UID)->assertJsonPath('attendance.status', StudentAttendance::STATUS_LATE);
        $this->tapAt('2030-09-02 16:30:00', self::OTHER_UID)->assertJsonPath('scan.direction', 'out')->assertJsonPath('attendance.status', StudentAttendance::STATUS_LATE);
        $this->tapAt('2030-09-02 16:30:00')->assertJsonPath('attendance.status', StudentAttendance::STATUS_PRESENT);
    }

    public function test_a_tap_on_a_rest_day_is_present(): void
    {
        $this->tapAt('2030-09-07 10:00:00')->assertJsonPath('attendance.status', StudentAttendance::STATUS_PRESENT);
    }

    public function test_a_pay_holiday_tap_is_present_but_a_special_working_day_is_a_normal_workday(): void
    {
        Holiday::factory()->create(['date' => '2030-09-02', 'type' => Holiday::TYPE_REGULAR]);
        Holiday::factory()->create(['date' => '2030-09-03', 'type' => Holiday::TYPE_SPECIAL_WORKING]);

        $this->tapAt('2030-09-02 09:00:00')->assertJsonPath('attendance.status', StudentAttendance::STATUS_PRESENT);
        $this->tapAt('2030-09-03 09:00:00')->assertJsonPath('attendance.status', StudentAttendance::STATUS_LATE);
    }

    public function test_a_tap_before_the_first_assignment_is_present_and_still_logged(): void
    {
        $this->employee->workScheduleAssignments()->update(['effective_from' => '2030-10-01']);

        $this->tapAt('2030-09-02 09:00:00')->assertJsonPath('attendance.status', StudentAttendance::STATUS_PRESENT);

        $this->assertSame(1, $this->employee->timeLogs()->count());
    }

    public function test_a_separated_employees_card_keeps_the_unchanged_404_and_writes_nothing(): void
    {
        $this->createActiveSchoolYear();
        $this->employee->forceFill(['employment_status' => Employee::STATUS_SEPARATED, 'separation_date' => '2030-08-31'])->save();

        $this->travelToManila('2030-09-02 07:00:00');
        $this->postScan(['rfid' => self::EMPLOYEE_UID])
            ->assertNotFound()
            ->assertExactJson(['message' => AttendanceController::STUDENT_NOT_FOUND_MESSAGE]);

        $this->assertSame(0, EmployeeTimeLog::count());
    }

    public function test_a_tap_across_the_manila_midnight_is_dated_by_the_manila_day(): void
    {
        $this->tapAt('2030-09-02 23:59:30')->assertJsonPath('scan.date', '2030-09-02')->assertJsonPath('scan.direction', 'in');
        $this->tapAt('2030-09-03 00:00:40')->assertJsonPath('scan.date', '2030-09-03')->assertJsonPath('scan.direction', 'out');

        $this->assertSame(['2030-09-02', '2030-09-03'], $this->employee->timeLogs()->orderBy('id')->get()->map(fn (EmployeeTimeLog $log) => $log->date->toDateString())->all());
    }

    public function test_a_lower_case_uid_resolves_the_employee(): void
    {
        $this->travelToManila('2030-09-02 07:00:00');

        $this->postScan(['rfid' => strtolower(self::EMPLOYEE_UID)])->assertOk()->assertJsonPath('student.first_name', 'Lorna');
    }

    public function test_a_card_on_both_a_student_and_an_employee_answers_with_the_student(): void
    {
        $schoolYear = $this->createActiveSchoolYear();
        $student = $this->enrollStudent($this->createJhsSection($schoolYear), ['rfid' => self::EMPLOYEE_UID, 'last_name' => self::ABAD]);

        $this->travelToManila('2030-09-02 07:00:00');
        $this->postScan(['rfid' => self::EMPLOYEE_UID])
            ->assertOk()
            ->assertJsonPath('student.id', $student->id)
            ->assertJsonPath('student.last_name', self::ABAD);

        $this->assertSame(0, EmployeeTimeLog::count());
        $this->assertSame(1, StudentAttendance::count());
    }

    public function test_a_tap_before_five_after_a_dangling_in_is_the_previous_nights_out(): void
    {
        $this->tapAt('2030-09-02 18:00:00')->assertJsonPath('scan.direction', 'in');
        $this->tapAt('2030-09-03 02:00:00')->assertJsonPath('scan.direction', 'out');
        $this->tapAt('2030-09-03 07:30:00')->assertJsonPath('scan.direction', 'in');

        $this->createScheduledEmployee(['rfid' => self::OTHER_UID]);
        $this->tapAt('2030-09-02 18:00:00', self::OTHER_UID);
        $this->tapAt('2030-09-03 04:59:00', self::OTHER_UID)->assertJsonPath('scan.direction', 'out');

        $lateEmployeeUid = '04:A1:B2:C3:D6';
        $this->createScheduledEmployee(['rfid' => $lateEmployeeUid]);
        $this->tapAt('2030-09-02 18:00:00', $lateEmployeeUid);
        $this->tapAt('2030-09-03 05:00:00', $lateEmployeeUid)->assertJsonPath('scan.direction', 'in');
    }
}
