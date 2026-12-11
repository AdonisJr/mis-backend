<?php

namespace Tests\Feature;

use App\Http\Controllers\PayPeriodController;
use App\Models\PayPeriod;
use App\Models\PaySchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollSetup;
use Tests\TestCase;

class PayPeriodGenerationTest extends TestCase
{
    use InteractsWithPayrollSetup;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    /**
     * @return list<string> start, end, pay date and cut-off index of the period starting on $startDate
     */
    private function describePeriod(PaySchedule $schedule, string $startDate): array
    {
        $period = $this->findPeriod($schedule, $startDate);

        return [$period->start_date->toDateString(), $period->end_date->toDateString(), $period->pay_date->toDateString(), (string) $period->cutoff_index];
    }

    public function test_semi_monthly_2027_generates_24_periods_with_month_end_cutoffs(): void
    {
        $schedule = $this->findSeededSchedule();

        $generateResponse = $this->generatePeriods($schedule, 2027)->assertOk();

        $generateResponse->assertJsonPath('created_count', 24)->assertJsonPath('skipped_count', 0)->assertJsonCount(24, 'pay_periods');
        $this->assertSame(['2027-01-01', '2027-01-15', '2027-01-15', '1'], $this->describePeriod($schedule, '2027-01-01'));
        $this->assertSame(['2027-01-16', '2027-01-31', '2027-01-29', '2'], $this->describePeriod($schedule, '2027-01-16'));
        $this->assertSame(['2027-02-16', '2027-02-28', '2027-02-26', '2'], $this->describePeriod($schedule, '2027-02-16'));
        $this->assertSame(['2027-04-16', '2027-04-30', '2027-04-30', '2'], $this->describePeriod($schedule, '2027-04-16'));
    }

    public function test_leap_february_2028_ends_on_the_29th(): void
    {
        $semiSchedule = $this->findSeededSchedule();
        $monthlySchedule = PaySchedule::factory()->monthly()->create();

        $this->generatePeriods($semiSchedule, 2028)->assertOk();
        $this->generatePeriods($monthlySchedule, 2028)->assertOk();

        $this->assertSame(['2028-02-16', '2028-02-29', '2028-02-29', '2'], $this->describePeriod($semiSchedule, '2028-02-16'));
        $this->assertSame(['2028-02-01', '2028-02-29', '2028-02-29', '1'], $this->describePeriod($monthlySchedule, '2028-02-01'));
    }

    public function test_monthly_2027_generates_12_periods_paid_on_the_last_working_day(): void
    {
        $schedule = PaySchedule::factory()->monthly()->create();

        $this->generatePeriods($schedule, 2027)->assertOk()->assertJsonPath('created_count', 12);

        $this->assertSame('2027-01-29', $this->findPeriod($schedule, '2027-01-01')->pay_date->toDateString());
        $this->assertSame('2027-02-26', $this->findPeriod($schedule, '2027-02-01')->pay_date->toDateString());
        $this->assertSame('2027-04-30', $this->findPeriod($schedule, '2027-04-01')->pay_date->toDateString());
        $this->assertSame('2027-07-30', $this->findPeriod($schedule, '2027-07-01')->pay_date->toDateString());
    }

    public function test_pay_dates_on_a_saturday_or_sunday_move_back_to_friday(): void
    {
        $schedule = $this->findSeededSchedule();

        $this->generatePeriods($schedule, 2027)->assertOk();

        $this->assertSame(['2027-05-01', '2027-05-15', '2027-05-14', '1'], $this->describePeriod($schedule, '2027-05-01'));
        $this->assertSame(['2027-08-01', '2027-08-15', '2027-08-13', '1'], $this->describePeriod($schedule, '2027-08-01'));
    }

    public function test_weekly_friday_2027_generates_53_periods_indexed_within_their_month(): void
    {
        $schedule = PaySchedule::factory()->weekly(5)->create();

        $this->generatePeriods($schedule, 2027)->assertOk()->assertJsonPath('created_count', 53);

        $this->assertSame(['2026-12-26', '2027-01-01', '2027-01-01', '1'], $this->describePeriod($schedule, '2026-12-26'));
        $januaryIndexes = $schedule->periods()->whereDate('end_date', '>=', '2027-01-01')->whereDate('end_date', '<=', '2027-01-31')->orderBy('start_date')->pluck('cutoff_index')->all();
        $februaryIndexes = $schedule->periods()->whereDate('end_date', '>=', '2027-02-01')->whereDate('end_date', '<=', '2027-02-28')->orderBy('start_date')->pluck('cutoff_index')->all();
        $this->assertSame([1, 2, 3, 4, 5], $januaryIndexes);
        $this->assertSame([1, 2, 3, 4], $februaryIndexes);
    }

    public function test_a_weekly_saturday_anchor_pays_on_the_friday_before(): void
    {
        $schedule = PaySchedule::factory()->weekly(6)->create();

        $this->generatePeriods($schedule, 2027)->assertOk();

        $this->assertSame(['2026-12-27', '2027-01-02', '2027-01-01', '1'], $this->describePeriod($schedule, '2026-12-27'));
    }

    public function test_a_holiday_moves_the_pay_date_back_a_working_day(): void
    {
        $this->swapHolidays(['2027-01-15', '2027-01-29']);
        $schedule = $this->findSeededSchedule();

        $this->generatePeriods($schedule, 2027)->assertOk();

        $this->assertSame('2027-01-14', $this->findPeriod($schedule, '2027-01-01')->pay_date->toDateString());
        // 01-31 is a Sunday and 01-29 a holiday, so the pay date lands on Thursday
        $this->assertSame('2027-01-28', $this->findPeriod($schedule, '2027-01-16')->pay_date->toDateString());
    }

    public function test_regeneration_is_idempotent_and_refills_a_deleted_open_period(): void
    {
        $schedule = $this->findSeededSchedule();
        $this->generatePeriods($schedule, 2027)->assertOk();

        $this->generatePeriods($schedule, 2027)->assertOk()->assertJsonPath('created_count', 0)->assertJsonPath('skipped_count', 24);
        $this->assertSame(24, $schedule->periods()->count());

        $this->findPeriod($schedule, '2027-03-16')->delete();

        $this->generatePeriods($schedule, 2027)->assertOk()->assertJsonPath('created_count', 1)->assertJsonPath('skipped_count', 23);
        $this->assertSame(24, $schedule->periods()->count());
    }

    public function test_a_candidate_overlapping_an_existing_period_is_skipped_not_duplicated(): void
    {
        $schedule = $this->findSeededSchedule();
        PayPeriod::factory()->create(['pay_schedule_id' => $schedule->id, 'start_date' => '2027-01-10', 'end_date' => '2027-01-20', 'pay_date' => '2027-01-20']);

        $this->generatePeriods($schedule, 2027)->assertOk()->assertJsonPath('created_count', 22)->assertJsonPath('skipped_count', 2);

        $this->assertSame(23, $schedule->periods()->count());
        $this->assertSame(0, $schedule->periods()->whereDate('start_date', '2027-01-01')->count());
    }

    public function test_an_inactive_schedule_cannot_generate_periods(): void
    {
        $schedule = PaySchedule::factory()->inactive()->create();

        $this->generatePeriods($schedule, 2027)->assertUnprocessable()->assertExactJson(['message' => PayPeriodController::INACTIVE_SCHEDULE_MESSAGE]);

        $this->assertSame(0, PayPeriod::count());
    }

    public function test_generation_rejects_an_invalid_year_and_a_missing_schedule(): void
    {
        $schedule = $this->findSeededSchedule();
        $generateUrl = self::PAY_SCHEDULES_URL.'/'.$schedule->id.'/periods';

        foreach ([['year' => '1999'], ['year' => '2101'], ['year' => 'abc'], ['year' => '2027.5'], []] as $invalidPayload) {
            $this->withToken($this->hrToken)->postJson($generateUrl, $invalidPayload)->assertUnprocessable()->assertJsonValidationErrors('year');
        }

        $this->assertSame(0, PayPeriod::count());
        $this->withToken($this->hrToken)->postJson(self::PAY_SCHEDULES_URL.'/'.self::MISSING_ID.'/periods', ['year' => 2027])->assertNotFound();
    }

    public function test_generated_periods_have_the_exact_keys_and_open_status(): void
    {
        $generateResponse = $this->generatePeriods($this->findSeededSchedule(), 2027)->assertOk();

        $this->assertSame(['created_count', 'skipped_count', 'pay_periods'], array_keys($generateResponse->json()));
        $this->assertSame(self::PERIOD_KEYS, array_keys($generateResponse->json('pay_periods.0')));
        $this->assertSame(['open'], array_values(array_unique(array_column($generateResponse->json('pay_periods'), 'status'))));
        $this->assertSame('2027-01-01', $generateResponse->json('pay_periods.0.start_date'));
    }
}
