<?php

namespace Tests\Feature;

use App\Http\Controllers\WorkScheduleController;
use App\Http\Requests\StoreDepartmentRequest;
use App\Http\Requests\StoreWorkScheduleRequest;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithTimekeeping;
use Tests\TestCase;

class WorkScheduleCrudTest extends TestCase
{
    use InteractsWithTimekeeping;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildSchedulePayload(array $overrides = []): array
    {
        return [
            'name' => 'Night Shift',
            'break_minutes' => 30,
            'grace_minutes' => 10,
            'days' => [
                ['weekday' => 1, 'start_time' => '08:00', 'end_time' => '17:00'],
                ['weekday' => 2, 'start_time' => '08:00', 'end_time' => '17:00'],
            ],
            ...$overrides,
        ];
    }

    public function test_list_returns_the_exact_keys_by_name_with_the_seeded_regular_values(): void
    {
        WorkSchedule::factory()->create(['name' => 'Alpha Shift']);

        $listResponse = $this->withToken($this->hrToken)->getJson(self::WORK_SCHEDULES_URL)->assertOk();

        $this->assertSame(['work_schedules'], array_keys($listResponse->json()));
        $this->assertSame(['Alpha Shift', 'Regular'], array_column($listResponse->json('work_schedules'), 'name'));
        $regularSchedule = $listResponse->json('work_schedules.1');
        $this->assertSame(self::SCHEDULE_KEYS, array_keys($regularSchedule));
        $this->assertSame(self::SCHEDULE_DAY_KEYS, array_keys($regularSchedule['days'][0]));
        $this->assertSame([60, 15, [1, 2, 3, 4, 5], [6, 7], true, true, false], [
            $regularSchedule['break_minutes'], $regularSchedule['grace_minutes'], array_column($regularSchedule['days'], 'weekday'), $regularSchedule['rest_days'],
            $regularSchedule['is_active'], $regularSchedule['is_default'], $regularSchedule['is_used'],
        ]);
        $this->assertSame(['07:30', '16:30'], [$regularSchedule['days'][0]['start_time'], $regularSchedule['days'][0]['end_time']]);
    }

    public function test_list_filters_by_status_and_search(): void
    {
        WorkSchedule::factory()->inactive()->create(['name' => 'Dormant Shift']);
        WorkSchedule::factory()->create(['name' => 'Alpha Shift']);

        $this->withToken($this->hrToken)->getJson(self::WORK_SCHEDULES_URL.'?status=inactive')->assertOk()->assertJsonCount(1, 'work_schedules')->assertJsonPath('work_schedules.0.name', 'Dormant Shift');
        $this->withToken($this->hrToken)->getJson(self::WORK_SCHEDULES_URL.'?status=active')->assertOk()->assertJsonCount(2, 'work_schedules');
        $this->withToken($this->hrToken)->getJson(self::WORK_SCHEDULES_URL.'?search=alp')->assertOk()->assertJsonCount(1, 'work_schedules')->assertJsonPath('work_schedules.0.name', 'Alpha Shift');
        $this->withToken($this->hrToken)->getJson(self::WORK_SCHEDULES_URL.'?status=bogus')->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_show_returns_the_schedule_and_404_for_an_unknown_id(): void
    {
        $schedule = WorkSchedule::factory()->create();

        $showResponse = $this->withToken($this->hrToken)->getJson(self::WORK_SCHEDULES_URL.'/'.$schedule->id)->assertOk();

        $this->assertSame(['work_schedule'], array_keys($showResponse->json()));
        $this->assertSame(self::SCHEDULE_KEYS, array_keys($showResponse->json('work_schedule')));
        $this->withToken($this->hrToken)->getJson(self::WORK_SCHEDULES_URL.'/'.self::MISSING_ID)->assertNotFound();
    }

    public function test_create_stores_the_schedule_and_its_days(): void
    {
        $createResponse = $this->withToken($this->hrToken)->postJson(self::WORK_SCHEDULES_URL, $this->buildSchedulePayload())->assertCreated();

        $this->assertSame(self::SCHEDULE_KEYS, array_keys($createResponse->json('work_schedule')));
        $createResponse->assertJsonPath('work_schedule.name', 'Night Shift')
            ->assertJsonPath('work_schedule.rest_days', [3, 4, 5, 6, 7])
            ->assertJsonPath('work_schedule.is_default', false)
            ->assertJsonPath('work_schedule.is_used', false)
            ->assertJsonPath('work_schedule.days.1.end_time', '17:00');
        $storedSchedule = WorkSchedule::where('name', 'Night Shift')->firstOrFail();
        $this->assertSame(['08:00:00', '17:00:00'], [$storedSchedule->days->first()->start_time, $storedSchedule->days->first()->end_time]);
    }

    public function test_create_rejects_invalid_fields_on_the_exact_key(): void
    {
        $validDay = ['weekday' => 1, 'start_time' => '08:00', 'end_time' => '17:00'];
        $invalidPayloads = [
            'name' => ['name' => ''],
            'name ' => ['name' => str_repeat('A', 101)],
            'break_minutes' => ['break_minutes' => 241],
            'grace_minutes' => ['grace_minutes' => 121],
            'days' => ['days' => []],
            'days.0.weekday' => ['days' => [[...$validDay, 'weekday' => 8]]],
            'days.1.weekday' => ['days' => [$validDay, $validDay]],
            'days.0.start_time' => ['days' => [[...$validDay, 'start_time' => '7:30']]],
            'days.0.end_time' => ['days' => [[...$validDay, 'end_time' => 'noon']]],
        ];

        foreach ($invalidPayloads as $errorKey => $overrides) {
            $this->withToken($this->hrToken)->postJson(self::WORK_SCHEDULES_URL, $this->buildSchedulePayload($overrides))
                ->assertUnprocessable()
                ->assertJsonValidationErrors([trim($errorKey)]);
        }

        $this->assertSame(1, WorkSchedule::count());
    }

    public function test_an_end_time_equal_to_or_before_the_start_is_refused_on_the_day(): void
    {
        foreach (['08:00', '07:00'] as $endTime) {
            $this->withToken($this->hrToken)->postJson(self::WORK_SCHEDULES_URL, $this->buildSchedulePayload(['days' => [['weekday' => 1, 'start_time' => '08:00', 'end_time' => $endTime]]]))
                ->assertUnprocessable()
                ->assertJsonPath('errors', ['days.0.end_time' => [StoreWorkScheduleRequest::END_TIME_MESSAGE]]);
        }
    }

    public function test_a_duplicate_name_is_refused_ignoring_case_but_the_own_name_is_kept_on_update(): void
    {
        $schedule = WorkSchedule::factory()->create(['name' => 'Alpha Shift']);

        $this->withToken($this->hrToken)->postJson(self::WORK_SCHEDULES_URL, $this->buildSchedulePayload(['name' => 'ALPHA shift']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', StoreDepartmentRequest::NAME_TAKEN_MESSAGE);
        $this->withToken($this->hrToken)->putJson(self::WORK_SCHEDULES_URL.'/'.$schedule->id, $this->buildSchedulePayload(['name' => 'Alpha Shift']))->assertOk();
        $this->withToken($this->hrToken)->putJson(self::WORK_SCHEDULES_URL.'/'.$schedule->id, $this->buildSchedulePayload(['name' => 'Regular']))->assertUnprocessable()->assertJsonValidationErrors(['name']);
    }

    public function test_update_replaces_the_days(): void
    {
        $schedule = WorkSchedule::factory()->create();

        $updateResponse = $this->withToken($this->hrToken)->putJson(self::WORK_SCHEDULES_URL.'/'.$schedule->id, $this->buildSchedulePayload(['days' => [['weekday' => 6, 'start_time' => '09:00', 'end_time' => '13:00']]]))->assertOk();

        $updateResponse->assertJsonCount(1, 'work_schedule.days')->assertJsonPath('work_schedule.days.0.weekday', 6);
        $this->assertSame([6], WorkScheduleDay::where('work_schedule_id', $schedule->id)->pluck('weekday')->all());
        $this->withToken($this->hrToken)->putJson(self::WORK_SCHEDULES_URL.'/'.self::MISSING_ID, $this->buildSchedulePayload(['name' => 'Other Shift']))->assertNotFound();
    }

    public function test_deactivate_and_reactivate_flip_the_flag(): void
    {
        $schedule = WorkSchedule::factory()->create();

        $this->withToken($this->hrToken)->putJson(self::WORK_SCHEDULES_URL.'/'.$schedule->id.'/deactivate')->assertOk()->assertJsonPath('work_schedule.is_active', false);
        $this->assertFalse($schedule->fresh()->is_active);
        $this->withToken($this->hrToken)->putJson(self::WORK_SCHEDULES_URL.'/'.$schedule->id.'/reactivate')->assertOk()->assertJsonPath('work_schedule.is_active', true);
        $this->withToken($this->hrToken)->putJson(self::WORK_SCHEDULES_URL.'/'.self::MISSING_ID.'/deactivate')->assertNotFound();
    }

    public function test_the_default_schedule_cannot_be_deactivated_or_deleted(): void
    {
        $defaultUrl = self::WORK_SCHEDULES_URL.'/'.WorkSchedule::findDefault()->id;
        $lockedBody = ['message' => WorkScheduleController::DEFAULT_LOCKED_MESSAGE];

        $this->withToken($this->hrToken)->putJson($defaultUrl.'/deactivate')->assertUnprocessable()->assertExactJson($lockedBody);
        $this->withToken($this->hrToken)->deleteJson($defaultUrl)->assertUnprocessable()->assertExactJson($lockedBody);

        $this->assertTrue(WorkSchedule::findDefault()->is_active);
    }

    public function test_a_used_schedule_cannot_be_deleted_but_an_unused_one_goes_with_its_days(): void
    {
        $usedSchedule = WorkSchedule::factory()->create();
        $this->createScheduledEmployee()->workScheduleAssignments()->create(['work_schedule_id' => $usedSchedule->id, 'effective_from' => '2030-01-01']);
        $unusedSchedule = WorkSchedule::factory()->create();

        $this->withToken($this->hrToken)->deleteJson(self::WORK_SCHEDULES_URL.'/'.$usedSchedule->id)
            ->assertUnprocessable()
            ->assertExactJson(['message' => WorkScheduleController::USED_DELETE_MESSAGE]);
        $this->withToken($this->hrToken)->deleteJson(self::WORK_SCHEDULES_URL.'/'.$unusedSchedule->id)->assertNoContent();

        $this->assertNotNull($usedSchedule->fresh());
        $this->assertNull($unusedSchedule->fresh());
        $this->assertSame(0, WorkScheduleDay::where('work_schedule_id', $unusedSchedule->id)->count());
        $this->withToken($this->hrToken)->deleteJson(self::WORK_SCHEDULES_URL.'/'.self::MISSING_ID)->assertNotFound();
    }
}
