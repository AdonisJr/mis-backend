<?php

namespace Tests\Feature;

use App\Http\Controllers\PayPeriodController;
use App\Models\PayPeriod;
use App\Models\PaySchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollSetup;
use Tests\TestCase;

class PayPeriodTest extends TestCase
{
    use InteractsWithPayrollSetup;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    public function test_list_filters_by_year_and_status_in_start_date_order(): void
    {
        $schedule = $this->findSeededSchedule();
        $this->generatePeriods($schedule, 2027)->assertOk();
        $this->generatePeriods($schedule, 2028)->assertOk();
        $this->findPeriod($schedule, '2027-01-16')->forceFill(['status' => PayPeriod::STATUS_IN_PAYROLL])->save();
        $periodsUrl = self::PAY_SCHEDULES_URL.'/'.$schedule->id.'/periods';

        $yearResponse = $this->withToken($this->hrToken)->getJson($periodsUrl.'?year=2027')->assertOk()->assertJsonCount(24, 'pay_periods');
        $this->assertSame(self::PERIOD_KEYS, array_keys($yearResponse->json('pay_periods.0')));
        $this->assertSame('2027-01-01', $yearResponse->json('pay_periods.0.start_date'));
        $this->assertSame('2027-12-16', $yearResponse->json('pay_periods.23.start_date'));
        $this->withToken($this->hrToken)->getJson($periodsUrl.'?year=2027&status=in_payroll')->assertJsonCount(1, 'pay_periods')->assertJsonPath('pay_periods.0.start_date', '2027-01-16');
        $this->withToken($this->hrToken)->getJson($periodsUrl.'?year=2028&status=paid')->assertJsonCount(0, 'pay_periods');
        $this->withToken($this->hrToken)->getJson($periodsUrl.'?year=1999')->assertUnprocessable()->assertJsonValidationErrors('year');
        $this->withToken($this->hrToken)->getJson($periodsUrl.'?status=bogus')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->withToken($this->hrToken)->getJson(self::PAY_SCHEDULES_URL.'/'.self::MISSING_ID.'/periods')->assertNotFound();
    }

    public function test_list_defaults_to_the_current_year(): void
    {
        $schedule = PaySchedule::factory()->create();
        $currentYear = today()->year;
        PayPeriod::factory()->create(['pay_schedule_id' => $schedule->id, 'start_date' => $currentYear.'-01-01', 'end_date' => $currentYear.'-01-15', 'pay_date' => $currentYear.'-01-15']);
        PayPeriod::factory()->create(['pay_schedule_id' => $schedule->id, 'start_date' => ($currentYear + 1).'-01-01', 'end_date' => ($currentYear + 1).'-01-15', 'pay_date' => ($currentYear + 1).'-01-15']);

        $this->withToken($this->hrToken)->getJson(self::PAY_SCHEDULES_URL.'/'.$schedule->id.'/periods')
            ->assertOk()
            ->assertJsonCount(1, 'pay_periods')
            ->assertJsonPath('pay_periods.0.start_date', $currentYear.'-01-01');
    }

    public function test_delete_removes_an_open_period(): void
    {
        $period = PayPeriod::factory()->create();

        $this->withToken($this->hrToken)->deleteJson(self::PAY_PERIODS_URL.'/'.$period->id)->assertNoContent();

        $this->assertDatabaseMissing('pay_periods', ['id' => $period->id]);
    }

    public function test_delete_refuses_a_period_that_is_not_open_and_a_missing_one(): void
    {
        $inPayrollPeriod = PayPeriod::factory()->inPayroll()->create();
        $paidPeriod = PayPeriod::factory()->paid()->create();

        foreach ([$inPayrollPeriod, $paidPeriod] as $lockedPeriod) {
            $this->withToken($this->hrToken)->deleteJson(self::PAY_PERIODS_URL.'/'.$lockedPeriod->id)
                ->assertUnprocessable()
                ->assertExactJson(['message' => PayPeriodController::NOT_OPEN_MESSAGE]);
        }

        $this->assertSame(2, PayPeriod::count());
        $this->withToken($this->hrToken)->deleteJson(self::PAY_PERIODS_URL.'/'.self::MISSING_ID)->assertNotFound();
    }
}
