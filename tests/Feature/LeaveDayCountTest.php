<?php

namespace Tests\Feature;

use App\Http\Requests\PreviewLeaveDayCountRequest;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\WorkSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\TestCase;

class LeaveDayCountTest extends TestCase
{
    use InteractsWithLeave;
    use RefreshDatabase;

    private const DAY_COUNT_URL = self::LEAVE_REQUESTS_URL.'/day-count';

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employee = $this->createScheduledEmployee();
    }

    private function previewDays(Employee $employee, string $startDate, string $endDate, ?string $portion = null): TestResponse
    {
        $query = ['employee_id' => $employee->id, 'start_date' => $startDate, 'end_date' => $endDate, 'half_day_portion' => $portion];

        return $this->actAsHr()->getJson(self::DAY_COUNT_URL.'?'.http_build_query(array_filter($query, fn ($value) => $value !== null)));
    }

    private function createEmployeeOnSchedule(WorkSchedule $schedule, string $effectiveFrom, array $employeeFields = []): Employee
    {
        $employee = Employee::factory()->create($employeeFields);
        $employee->workScheduleAssignments()->create(['work_schedule_id' => $schedule->id, 'effective_from' => $effectiveFrom]);

        return $employee;
    }

    public function test_a_full_working_week_counts_five_days(): void
    {
        $this->previewDays($this->employee, '2030-09-16', '2030-09-20')->assertOk()
            ->assertJsonPath('days', '5.00')
            ->assertJsonPath('working_dates', ['2030-09-16', '2030-09-17', '2030-09-18', '2030-09-19', '2030-09-20']);
    }

    public function test_the_weekend_is_skipped(): void
    {
        $this->previewDays($this->employee, '2030-09-20', '2030-09-23')->assertOk()
            ->assertJsonPath('days', '2.00')
            ->assertJsonPath('working_dates', ['2030-09-20', '2030-09-23']);
    }

    public function test_pay_holidays_are_skipped_but_special_working_and_school_declared_days_count(): void
    {
        Holiday::factory()->create(['date' => '2030-09-24', 'type' => Holiday::TYPE_REGULAR]);
        Holiday::factory()->create(['date' => '2030-09-25', 'type' => Holiday::TYPE_SPECIAL_NON_WORKING]);
        Holiday::factory()->create(['date' => '2030-09-26', 'type' => Holiday::TYPE_SPECIAL_WORKING]);
        Holiday::factory()->create(['date' => '2030-09-27', 'type' => Holiday::TYPE_SCHOOL_DECLARED_NO_CLASS]);

        $this->previewDays($this->employee, '2030-09-23', '2030-09-27')->assertOk()
            ->assertJsonPath('working_dates', ['2030-09-23', '2030-09-26', '2030-09-27']);
    }

    public function test_a_six_day_schedule_counts_saturday(): void
    {
        $schedule = WorkSchedule::factory()->create();
        $schedule->days()->create(['weekday' => 6, 'start_time' => '08:00:00', 'end_time' => '12:00:00']);
        $sixDayEmployee = $this->createEmployeeOnSchedule($schedule, '2020-01-01');

        $this->previewDays($sixDayEmployee, '2030-09-20', '2030-09-23')->assertOk()
            ->assertJsonPath('working_dates', ['2030-09-20', '2030-09-21', '2030-09-23']);
    }

    public function test_dates_before_the_first_assignment_and_after_separation_do_not_count(): void
    {
        $lateEmployee = $this->createEmployeeOnSchedule(WorkSchedule::findDefault(), '2030-09-23');
        $separatedEmployee = $this->createEmployeeOnSchedule(WorkSchedule::findDefault(), '2020-01-01', ['separation_date' => '2030-09-18']);

        $this->previewDays($lateEmployee, '2030-09-16', '2030-09-20')->assertOk()->assertJsonPath('days', '0.00')->assertJsonPath('working_dates', []);
        $this->previewDays($separatedEmployee, '2030-09-16', '2030-09-20')->assertOk()->assertJsonPath('working_dates', ['2030-09-16', '2030-09-17', '2030-09-18']);
        $this->previewDays($separatedEmployee, '2030-09-19', '2030-09-20')->assertOk()->assertJsonPath('days', '0.00');
    }

    public function test_a_schedule_switch_inside_the_range_is_followed_date_by_date(): void
    {
        $thursdayOnly = WorkSchedule::factory()->create();
        $thursdayOnly->days()->delete();
        $thursdayOnly->days()->create(['weekday' => 4, 'start_time' => '08:00:00', 'end_time' => '17:00:00']);
        $switchingEmployee = $this->createScheduledEmployee();
        $switchingEmployee->workScheduleAssignments()->create(['work_schedule_id' => $thursdayOnly->id, 'effective_from' => '2030-09-19']);

        $this->previewDays($switchingEmployee, '2030-09-16', '2030-09-20')->assertOk()
            ->assertJsonPath('working_dates', ['2030-09-16', '2030-09-17', '2030-09-18', '2030-09-19']);
    }

    public function test_the_preview_returns_the_keys_and_splits_the_days_by_year(): void
    {
        $previewResponse = $this->previewDays($this->employee, '2030-12-30', '2031-01-02')->assertOk();

        $this->assertSame(['days', 'days_by_year', 'working_dates'], array_keys($previewResponse->json()));
        $this->assertSame('4.00', $previewResponse->json('days'));
        $this->assertSame(['2030' => '2.00', '2031' => '2.00'], $previewResponse->json('days_by_year'));
        $this->assertStringContainsString('"days_by_year":{"2030":"2.00","2031":"2.00"}', $previewResponse->getContent());
    }

    public function test_a_half_day_previews_as_half_a_day(): void
    {
        $this->previewDays($this->employee, '2030-09-23', '2030-09-23', 'am')->assertOk()
            ->assertJsonPath('days', '0.50')
            ->assertJsonPath('days_by_year.2030', '0.50')
            ->assertJsonPath('working_dates', ['2030-09-23']);
    }

    public function test_the_preview_rejects_invalid_input_on_the_exact_key(): void
    {
        $invalidQueries = [
            ['employee_id', ['start_date' => '2030-09-16', 'end_date' => '2030-09-20']],
            ['employee_id', ['employee_id' => self::MISSING_ID, 'start_date' => '2030-09-16', 'end_date' => '2030-09-20']],
            ['start_date', ['employee_id' => $this->employee->id, 'end_date' => '2030-09-20']],
            ['end_date', ['employee_id' => $this->employee->id, 'start_date' => '2030-09-16']],
            ['end_date', ['employee_id' => $this->employee->id, 'start_date' => '2030-09-20', 'end_date' => '2030-09-16']],
            ['end_date', ['employee_id' => $this->employee->id, 'start_date' => '2030-01-01', 'end_date' => '2031-01-02']],
            ['half_day_portion', ['employee_id' => $this->employee->id, 'start_date' => '2030-09-16', 'end_date' => '2030-09-16', 'half_day_portion' => 'noon']],
            ['half_day_portion', ['employee_id' => $this->employee->id, 'start_date' => '2030-09-16', 'end_date' => '2030-09-17', 'half_day_portion' => 'pm']],
        ];

        foreach ($invalidQueries as [$errorKey, $query]) {
            $this->actAsHr()->getJson(self::DAY_COUNT_URL.'?'.http_build_query($query))->assertUnprocessable()->assertJsonValidationErrors([$errorKey]);
        }

        $this->actAsHr()->getJson(self::DAY_COUNT_URL.'?'.http_build_query(['employee_id' => $this->employee->id, 'start_date' => '2030-09-16', 'end_date' => '2030-09-17', 'half_day_portion' => 'pm']))
            ->assertJsonValidationErrors(['half_day_portion' => PreviewLeaveDayCountRequest::HALF_DAY_RANGE_MESSAGE]);
    }
}
