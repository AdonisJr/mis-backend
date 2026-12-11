<?php

namespace Tests\Feature\Concerns;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeTimeLog;
use App\Models\PayPeriod;
use App\Models\PaySchedule;
use App\Models\User;
use App\Models\WorkSchedule;

trait InteractsWithTimekeeping
{
    use InteractsWithAttendance;
    use InteractsWithHr;

    private const WORK_SCHEDULES_URL = self::HR_URL.'/work-schedules';

    private const HOLIDAYS_URL = self::HR_URL.'/holidays';

    private const DAILY_RECORDS_URL = self::HR_URL.'/daily-records';

    private const TIME_CORRECTIONS_URL = self::HR_URL.'/time-corrections';

    private const OVERTIME_REQUESTS_URL = self::HR_URL.'/overtime-requests';

    // 2030-09-01 is a Sunday: 09-02 Mon, 09-06 Fri, 09-07 Sat, 09-09 Mon, 09-13 Fri, 09-15 Sun
    private const PERIOD_START = '2030-09-01';

    private const PERIOD_END = '2030-09-15';

    private const PERIOD_PAY_DATE = '2030-09-13';

    private const TRAVEL_TO = '2030-09-20 12:00:00';

    private const EMPLOYEE_ROW_KEYS = ['id', 'employee_no', 'last_name', 'first_name', 'middle_name', 'suffix', 'department', 'position', 'employment_type', 'employment_status', 'hire_date', 'user', 'rfid'];

    private const SCHEDULE_KEYS = ['id', 'name', 'break_minutes', 'grace_minutes', 'days', 'rest_days', 'is_active', 'is_default', 'is_used', 'created_at', 'updated_at'];

    private const SCHEDULE_DAY_KEYS = ['weekday', 'start_time', 'end_time'];

    private const WORK_ASSIGNMENT_KEYS = ['id', 'work_schedule', 'effective_from', 'created_at'];

    private const HOLIDAY_KEYS = ['id', 'date', 'name', 'type', 'is_pay_holiday', 'created_at', 'updated_at'];

    private const DAILY_RECORD_KEYS = ['id', 'date', 'status', 'first_in', 'last_out', 'scheduled_start', 'scheduled_end', 'late_minutes', 'undertime_minutes', 'overtime_minutes', 'is_missing_out', 'is_early_in', 'is_cross_midnight', 'is_corrected', 'is_locked'];

    private const EMPLOYEE_REF_KEYS = ['id', 'employee_no', 'last_name', 'first_name', 'department'];

    private const PERIOD_SUMMARY_KEYS = ['id', 'pay_schedule_id', 'start_date', 'end_date', 'pay_date', 'status'];

    private const CORRECTION_KEYS = ['id', 'employee', 'date', 'time_in', 'time_out', 'reason', 'status', 'requested_by', 'decided_by', 'decided_at', 'can_decide', 'created_at', 'updated_at'];

    private const CORRECTION_DETAIL_KEYS = [...self::CORRECTION_KEYS, 'events'];

    private const OVERTIME_KEYS = ['id', 'employee', 'date', 'hours', 'reason', 'status', 'requested_by', 'decided_by', 'decided_at', 'can_decide', 'created_at', 'updated_at'];

    private const OVERTIME_DETAIL_KEYS = [...self::OVERTIME_KEYS, 'events'];

    private const EVENT_KEYS = ['id', 'action', 'from_status', 'to_status', 'payload', 'actor', 'created_at'];

    private const SUMMARY_ROW_KEYS = ['employee', 'days_worked', 'absences', 'rest_days', 'holidays', 'on_leave_days', 'late_minutes', 'undertime_minutes', 'overtime_minutes', 'missing_out_days', 'is_locked'];

    private const SUMMARY_KEYS = ['pay_period', 'as_of', 'is_locked', 'rows'];

    private const NOT_PERMITTED_BODY = ['message' => 'Only an admin or the head of the employee\'s department can approve or reject this request.'];

    private string $hrToken;

    private function setUpTimekeeping(): void
    {
        $this->hrToken = $this->createHrToken();
        $this->travelToManila(self::TRAVEL_TO);
    }

    // the guard keeps the first resolved user for the whole test, so a switch between users starts from clean guards
    private function actAsUser(User $user): static
    {
        $this->app->make('auth')->forgetGuards();

        return $this->withToken($this->createTokenFor($user));
    }

    private function actAsHr(): static
    {
        $this->app->make('auth')->forgetGuards();

        return $this->withToken($this->hrToken);
    }

    private function actAsAdmin(): static
    {
        $this->app->make('auth')->forgetGuards();
        $this->adminToken ??= $this->createAdminToken();

        return $this->withToken($this->adminToken);
    }

    /**
     * @param  array<string, mixed>  $employeeFields
     */
    private function createScheduledEmployee(array $employeeFields = []): Employee
    {
        $employee = Employee::factory()->create($employeeFields);
        $employee->workScheduleAssignments()->create(['work_schedule_id' => WorkSchedule::findDefault()->id, 'effective_from' => '2020-01-01']);
        $employee->payScheduleAssignments()->create(['pay_schedule_id' => PaySchedule::findDefault()->id, 'effective_from' => '2020-01-01']);

        return $employee;
    }

    private function createPeriod(string $status = PayPeriod::STATUS_OPEN): PayPeriod
    {
        $period = PayPeriod::factory()->create([
            'pay_schedule_id' => PaySchedule::findDefault()->id,
            'start_date' => self::PERIOD_START,
            'end_date' => self::PERIOD_END,
            'pay_date' => self::PERIOD_PAY_DATE,
        ]);

        $period->forceFill(['status' => $status])->save();

        return $period;
    }

    // the direction alternates per date, so three taps on one date are in, out, in
    private function logTap(Employee $employee, string $manilaDateTime): EmployeeTimeLog
    {
        $date = substr($manilaDateTime, 0, 10);
        $tapCount = $employee->timeLogs()->whereDate('date', $date)->count();

        return $employee->timeLogs()->create([
            'date' => $date,
            'scanned_at' => $manilaDateTime,
            'direction' => $tapCount % 2 === 0 ? EmployeeTimeLog::DIRECTION_IN : EmployeeTimeLog::DIRECTION_OUT,
        ]);
    }

    /** @return array<string, mixed>|null the derived record of one employee and date, read through the range list as hr */
    private function readRecord(Employee $employee, string $date): ?array
    {
        $listResponse = $this->withToken($this->hrToken)
            ->getJson(self::DAILY_RECORDS_URL.'?date_from='.$date.'&date_to='.$date.'&employee_id='.$employee->id)
            ->assertOk();

        return $listResponse->json('employees.0.records.0');
    }

    // an hr user who heads the subject's department; the head employee is linked to that user
    private function createHeadUser(Employee $subject): User
    {
        $headUser = User::factory()->hr()->create();
        $headEmployee = Employee::factory()->linkedTo($headUser)->create();
        $department = Department::factory()->create(['head_employee_id' => $headEmployee->id]);
        $subject->forceFill(['department_id' => $department->id])->save();

        return $headUser;
    }
}
