<?php

namespace Tests\Feature;

use App\Http\Requests\ShowLeaveCalendarRequest;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\TestCase;

class LeaveCalendarTest extends TestCase
{
    use InteractsWithLeave;
    use RefreshDatabase;

    private LeaveType $leaveType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->leaveType = $this->createLeaveType();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createLeave(string $state, Employee $employee, string $startDate, string $endDate, array $overrides = []): LeaveRequest
    {
        $factory = $state === LeaveRequest::STATUS_PENDING ? LeaveRequest::factory() : LeaveRequest::factory()->{$state}();

        return $factory->create([
            'employee_id' => $employee->id,
            'leave_type_id' => $this->leaveType->id,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'requested_by_user_id' => User::factory()->hr()->create()->id,
            ...$overrides,
        ]);
    }

    private function readCalendar(string $query): array
    {
        return $this->actAsHr()->getJson(self::LEAVE_CALENDAR_URL.'?'.$query)->assertOk()->json();
    }

    public function test_every_date_is_listed_and_entries_sit_only_on_working_dates_in_name_order(): void
    {
        $alpha = $this->createScheduledEmployee(['last_name' => 'Alpha', 'first_name' => 'Ana']);
        $bravo = $this->createScheduledEmployee(['last_name' => 'Bravo', 'first_name' => 'Ben']);
        $alphaRequest = $this->createLeave('approved', $alpha, '2030-09-19', '2030-09-23');
        $this->createLeave('approved', $bravo, '2030-09-17', '2030-09-19');

        $calendar = $this->readCalendar('date_from=2030-09-16&date_to=2030-09-22');

        $this->assertSame(['date_from', 'date_to', 'days'], array_keys($calendar));
        $this->assertSame(['2030-09-16', '2030-09-22'], [$calendar['date_from'], $calendar['date_to']]);
        $this->assertSame(['2030-09-16', '2030-09-17', '2030-09-18', '2030-09-19', '2030-09-20', '2030-09-21', '2030-09-22'], array_column($calendar['days'], 'date'));
        $this->assertSame(['date', 'entries'], array_keys($calendar['days'][0]));
        $this->assertSame([0, 1, 1, 2, 1, 0, 0], array_map(fn (array $day) => count($day['entries']), $calendar['days']));
        $thursdayEntries = $calendar['days'][3]['entries'];
        $this->assertSame(self::CALENDAR_ENTRY_KEYS, array_keys($thursdayEntries[0]));
        $this->assertSame(self::EMPLOYEE_REF_KEYS, array_keys($thursdayEntries[0]['employee']));
        $this->assertSame(self::LEAVE_TYPE_REF_KEYS, array_keys($thursdayEntries[0]['leave_type']));
        $this->assertSame(['Alpha', 'Bravo', $alphaRequest->id], [$thursdayEntries[0]['employee']['last_name'], $thursdayEntries[1]['employee']['last_name'], $thursdayEntries[0]['leave_request_id']]);
    }

    public function test_only_approved_requests_appear(): void
    {
        $employee = $this->createScheduledEmployee();
        $this->createLeave('pending', $employee, '2030-09-16', '2030-09-16');
        $this->createLeave('rejected', $employee, '2030-09-17', '2030-09-17');
        $this->createLeave('cancelled', $employee, '2030-09-18', '2030-09-18');
        $approved = $this->createLeave('approved', $employee, '2030-09-19', '2030-09-19');

        $calendar = $this->readCalendar('date_from=2030-09-16&date_to=2030-09-20');

        $this->assertSame([0, 0, 0, 1, 0], array_map(fn (array $day) => count($day['entries']), $calendar['days']));
        $this->assertSame($approved->id, $calendar['days'][3]['entries'][0]['leave_request_id']);
    }

    public function test_the_half_day_portion_is_shown_and_the_department_filter_applies(): void
    {
        $department = Department::factory()->create();
        $inDepartment = $this->createScheduledEmployee(['department_id' => $department->id]);
        $elsewhere = $this->createScheduledEmployee();
        $this->createLeave('approved', $inDepartment, '2030-09-18', '2030-09-18', ['half_day_portion' => 'pm', 'days' => '0.50', 'days_by_year' => [2030 => '0.50']]);
        $this->createLeave('approved', $elsewhere, '2030-09-18', '2030-09-18');

        $allEntries = $this->readCalendar('date_from=2030-09-18&date_to=2030-09-18')['days'][0]['entries'];
        $filtered = $this->readCalendar('date_from=2030-09-18&date_to=2030-09-18&department_id='.$department->id)['days'][0]['entries'];

        $this->assertCount(2, $allEntries);
        $this->assertSame([[$inDepartment->id, 'pm']], array_map(fn (array $entry) => [$entry['employee']['id'], $entry['half_day_portion']], $filtered));
    }

    public function test_the_calendar_rejects_invalid_ranges_on_the_exact_key(): void
    {
        $invalidQueries = [
            ['date_from', 'date_to=2030-09-20'],
            ['date_to', 'date_from=2030-09-20'],
            ['date_to', 'date_from=2030-09-20&date_to=2030-09-19'],
            ['date_from', 'date_from=20-09-2030&date_to=2030-09-22'],
            ['date_to', 'date_from=2030-09-01&date_to=2030-10-13'],
        ];

        foreach ($invalidQueries as [$errorKey, $query]) {
            $this->actAsHr()->getJson(self::LEAVE_CALENDAR_URL.'?'.$query)->assertUnprocessable()->assertJsonValidationErrors([$errorKey]);
        }

        $this->actAsHr()->getJson(self::LEAVE_CALENDAR_URL.'?date_from=2030-09-01&date_to=2030-10-13')->assertJsonValidationErrors(['date_to' => ShowLeaveCalendarRequest::SPAN_MESSAGE]);
        $this->assertCount(42, $this->readCalendar('date_from=2030-09-01&date_to=2030-10-12')['days']);
    }
}
