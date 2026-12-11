<?php

namespace Tests\Feature;

use App\Http\Requests\StoreHolidayRequest;
use App\Models\Holiday;
use App\Models\PayPeriod;
use App\Support\HolidayCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithTimekeeping;
use Tests\TestCase;

class HolidayCrudTest extends TestCase
{
    use InteractsWithTimekeeping;
    use RefreshDatabase;

    private const OPEN_PAY_DATE = '2030-09-13';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildHolidayPayload(array $overrides = []): array
    {
        return ['date' => '2030-12-25', 'name' => 'Christmas Day', 'type' => Holiday::TYPE_REGULAR, ...$overrides];
    }

    private function readPayDate(PayPeriod $period): string
    {
        return $period->fresh()->pay_date->toDateString();
    }

    public function test_list_filters_by_year_and_type_in_date_order_and_defaults_to_the_current_year(): void
    {
        Holiday::factory()->create(['date' => '2030-12-25', 'name' => 'Christmas Day']);
        Holiday::factory()->create(['date' => '2030-01-01', 'name' => 'New Year', 'type' => Holiday::TYPE_SPECIAL_NON_WORKING]);
        Holiday::factory()->create(['date' => '2031-01-01', 'name' => 'Next New Year']);

        $defaultResponse = $this->withToken($this->hrToken)->getJson(self::HOLIDAYS_URL)->assertOk();

        $this->assertSame(['holidays'], array_keys($defaultResponse->json()));
        $this->assertSame(['New Year', 'Christmas Day'], array_column($defaultResponse->json('holidays'), 'name'));
        $this->assertSame(self::HOLIDAY_KEYS, array_keys($defaultResponse->json('holidays.0')));
        $this->withToken($this->hrToken)->getJson(self::HOLIDAYS_URL.'?year=2031')->assertOk()->assertJsonCount(1, 'holidays');
        $this->withToken($this->hrToken)->getJson(self::HOLIDAYS_URL.'?type=special_non_working')->assertOk()->assertJsonCount(1, 'holidays')->assertJsonPath('holidays.0.name', 'New Year');
    }

    public function test_create_returns_201_with_the_pay_holiday_flag_per_type(): void
    {
        $this->withToken($this->hrToken)->postJson(self::HOLIDAYS_URL, $this->buildHolidayPayload())
            ->assertCreated()
            ->assertJsonPath('holiday.is_pay_holiday', true)
            ->assertJsonPath('holiday.date', '2030-12-25');
        $this->withToken($this->hrToken)->postJson(self::HOLIDAYS_URL, $this->buildHolidayPayload(['date' => '2030-12-26', 'type' => Holiday::TYPE_SCHOOL_DECLARED_NO_CLASS]))
            ->assertCreated()
            ->assertJsonPath('holiday.is_pay_holiday', false);
    }

    public function test_create_rejects_invalid_fields_on_the_exact_key(): void
    {
        $invalidPayloads = [
            ['date', ['date' => '']],
            ['date', ['date' => '2030-13-01']],
            ['date', ['date' => '2030-9-1']],
            ['date', ['date' => '1999-12-31']],
            ['date', ['date' => '2101-01-01']],
            ['name', ['name' => '']],
            ['name', ['name' => str_repeat('A', 101)]],
            ['type', ['type' => 'bogus']],
        ];

        foreach ($invalidPayloads as [$errorKey, $overrides]) {
            $this->withToken($this->hrToken)->postJson(self::HOLIDAYS_URL, $this->buildHolidayPayload($overrides))->assertUnprocessable()->assertJsonValidationErrors([$errorKey]);
        }

        $this->assertSame(0, Holiday::count());
    }

    public function test_a_second_holiday_on_one_date_is_refused_but_the_own_date_is_kept_on_update(): void
    {
        $holiday = Holiday::factory()->create(['date' => '2030-12-25']);
        Holiday::factory()->create(['date' => '2030-12-26']);

        $this->withToken($this->hrToken)->postJson(self::HOLIDAYS_URL, $this->buildHolidayPayload())
            ->assertUnprocessable()
            ->assertJsonPath('errors.date.0', StoreHolidayRequest::DATE_TAKEN_MESSAGE);
        $this->withToken($this->hrToken)->putJson(self::HOLIDAYS_URL.'/'.$holiday->id, $this->buildHolidayPayload(['name' => 'Renamed']))->assertOk()->assertJsonPath('holiday.name', 'Renamed');
        $this->withToken($this->hrToken)->putJson(self::HOLIDAYS_URL.'/'.$holiday->id, $this->buildHolidayPayload(['date' => '2030-12-26']))->assertUnprocessable()->assertJsonValidationErrors(['date']);
    }

    public function test_update_and_delete_work_and_unknown_ids_are_404(): void
    {
        $holiday = Holiday::factory()->create(['date' => '2030-12-25']);

        $this->withToken($this->hrToken)->putJson(self::HOLIDAYS_URL.'/'.$holiday->id, $this->buildHolidayPayload(['date' => '2030-12-24', 'type' => Holiday::TYPE_SPECIAL_WORKING]))
            ->assertOk()
            ->assertJsonPath('holiday.type', Holiday::TYPE_SPECIAL_WORKING);
        $this->withToken($this->hrToken)->deleteJson(self::HOLIDAYS_URL.'/'.$holiday->id)->assertNoContent();

        $this->assertNull($holiday->fresh());
        $this->withToken($this->hrToken)->putJson(self::HOLIDAYS_URL.'/'.self::MISSING_ID, $this->buildHolidayPayload())->assertNotFound();
        $this->withToken($this->hrToken)->deleteJson(self::HOLIDAYS_URL.'/'.self::MISSING_ID)->assertNotFound();
    }

    public function test_the_calendar_treats_only_regular_and_special_non_working_as_holidays(): void
    {
        $dates = [Holiday::TYPE_REGULAR => '2030-09-02', Holiday::TYPE_SPECIAL_NON_WORKING => '2030-09-03', Holiday::TYPE_SPECIAL_WORKING => '2030-09-04', Holiday::TYPE_SCHOOL_DECLARED_NO_CLASS => '2030-09-05'];

        foreach ($dates as $type => $date) {
            Holiday::factory()->create(['date' => $date, 'type' => $type]);
        }

        $calendar = app(HolidayCalendar::class);

        $this->assertSame([true, true, false, false, false], array_map(fn (string $date) => $calendar->isHoliday(CarbonImmutable::parse($date)), [...array_values($dates), '2030-09-06']));
    }

    public function test_a_regular_holiday_on_the_pay_date_moves_an_open_pay_date_back_and_removing_it_restores_it(): void
    {
        $period = $this->createPeriod();
        $this->assertSame(self::OPEN_PAY_DATE, $this->readPayDate($period));

        $holidayId = $this->withToken($this->hrToken)->postJson(self::HOLIDAYS_URL, $this->buildHolidayPayload(['date' => '2030-09-13']))->assertCreated()->json('holiday.id');

        $this->assertSame('2030-09-12', $this->readPayDate($period));

        $this->withToken($this->hrToken)->deleteJson(self::HOLIDAYS_URL.'/'.$holidayId)->assertNoContent();

        $this->assertSame(self::OPEN_PAY_DATE, $this->readPayDate($period));
    }

    public function test_a_special_working_day_shifts_nothing_until_it_becomes_a_regular_holiday(): void
    {
        $period = $this->createPeriod();

        $holidayId = $this->withToken($this->hrToken)->postJson(self::HOLIDAYS_URL, $this->buildHolidayPayload(['date' => '2030-09-13', 'type' => Holiday::TYPE_SPECIAL_WORKING]))->assertCreated()->json('holiday.id');
        $this->assertSame(self::OPEN_PAY_DATE, $this->readPayDate($period));

        $this->withToken($this->hrToken)->putJson(self::HOLIDAYS_URL.'/'.$holidayId, $this->buildHolidayPayload(['date' => '2030-09-13']))->assertOk();

        $this->assertSame('2030-09-12', $this->readPayDate($period));
    }

    public function test_a_period_in_payroll_never_moves(): void
    {
        $period = $this->createPeriod(PayPeriod::STATUS_IN_PAYROLL);

        $this->withToken($this->hrToken)->postJson(self::HOLIDAYS_URL, $this->buildHolidayPayload(['date' => '2030-09-13']))->assertCreated();

        $this->assertSame(self::OPEN_PAY_DATE, $this->readPayDate($period));
    }

    public function test_moving_the_holiday_to_the_day_before_restores_the_pay_date(): void
    {
        $period = $this->createPeriod();
        $holidayId = $this->withToken($this->hrToken)->postJson(self::HOLIDAYS_URL, $this->buildHolidayPayload(['date' => '2030-09-13']))->assertCreated()->json('holiday.id');
        $this->assertSame('2030-09-12', $this->readPayDate($period));

        $this->withToken($this->hrToken)->putJson(self::HOLIDAYS_URL.'/'.$holidayId, $this->buildHolidayPayload(['date' => '2030-09-12']))->assertOk();

        $this->assertSame(self::OPEN_PAY_DATE, $this->readPayDate($period));
    }
}
