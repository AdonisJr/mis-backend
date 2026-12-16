<?php

namespace Tests\Feature;

use App\Http\Controllers\PayScheduleController;
use App\Http\Requests\StoreDepartmentRequest;
use App\Models\Employee;
use App\Models\PayPeriod;
use App\Models\PayrollRun;
use App\Models\PaySchedule;
use App\Models\WithholdingTaxBracket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollSetup;
use Tests\TestCase;

class PayScheduleCrudTest extends TestCase
{
    use InteractsWithPayrollSetup;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    public function test_list_returns_every_schedule_in_name_order_with_the_exact_keys_and_a_status_filter(): void
    {
        PaySchedule::factory()->create(['name' => 'Zeta Schedule']);
        PaySchedule::factory()->inactive()->create(['name' => 'Alpha Schedule']);

        $listResponse = $this->withToken($this->hrToken)->getJson(self::PAY_SCHEDULES_URL)->assertOk();

        $this->assertSame(self::SCHEDULE_KEYS, array_keys($listResponse->json('pay_schedules.0')));
        $this->assertSame(['Alpha Schedule', 'Semi-monthly', 'Zeta Schedule'], array_column($listResponse->json('pay_schedules'), 'name'));
        $this->assertArrayNotHasKey('meta', $listResponse->json());
        $this->withToken($this->hrToken)->getJson(self::PAY_SCHEDULES_URL.'?status=inactive')->assertJsonCount(1, 'pay_schedules');
        $this->withToken($this->hrToken)->getJson(self::PAY_SCHEDULES_URL.'?search=zeta')->assertJsonCount(1, 'pay_schedules');
        $this->withToken($this->hrToken)->getJson(self::PAY_SCHEDULES_URL.'?status=bogus')->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_show_returns_the_schedule_and_404_for_a_missing_id(): void
    {
        $showResponse = $this->withToken($this->hrToken)->getJson(self::PAY_SCHEDULES_URL.'/'.$this->findSeededSchedule()->id)->assertOk();

        $this->assertSame(self::SCHEDULE_KEYS, array_keys($showResponse->json('pay_schedule')));
        $showResponse->assertJsonPath('pay_schedule.is_default', true)->assertJsonPath('pay_schedule.has_periods', false);
        $this->withToken($this->hrToken)->getJson(self::PAY_SCHEDULES_URL.'/'.self::MISSING_ID)->assertNotFound();
    }

    public function test_create_a_semi_monthly_schedule_returns_201(): void
    {
        $this->withToken($this->hrToken)
            ->postJson(self::PAY_SCHEDULES_URL, ['name' => 'Teachers', 'frequency' => 'semi_monthly', 'first_cutoff_end_day' => '10'])
            ->assertCreated()
            ->assertJsonPath('pay_schedule.name', 'Teachers')
            ->assertJsonPath('pay_schedule.first_cutoff_end_day', 10)
            ->assertJsonPath('pay_schedule.pay_weekday', null)
            ->assertJsonPath('pay_schedule.is_active', true)
            ->assertJsonPath('pay_schedule.is_default', false)
            ->assertJsonPath('pay_schedule.is_used', false);
    }

    public function test_weekly_and_monthly_schedules_store_only_their_own_rule(): void
    {
        $weeklyResponse = $this->withToken($this->hrToken)
            ->postJson(self::PAY_SCHEDULES_URL, ['name' => 'Weekly staff', 'frequency' => 'weekly', 'pay_weekday' => '4', 'first_cutoff_end_day' => 12])
            ->assertCreated();
        $monthlyResponse = $this->withToken($this->hrToken)
            ->postJson(self::PAY_SCHEDULES_URL, ['name' => 'Monthly staff', 'frequency' => 'monthly', 'first_cutoff_end_day' => 12, 'pay_weekday' => 4])
            ->assertCreated();

        $this->assertSame([null, 4], [$weeklyResponse->json('pay_schedule.first_cutoff_end_day'), $weeklyResponse->json('pay_schedule.pay_weekday')]);
        $this->assertSame([null, null], [$monthlyResponse->json('pay_schedule.first_cutoff_end_day'), $monthlyResponse->json('pay_schedule.pay_weekday')]);
    }

    public function test_create_rejects_invalid_fields(): void
    {
        $invalidCases = [
            'missing name' => [['frequency' => 'monthly'], 'name'],
            'long name' => [['name' => str_repeat('a', 101), 'frequency' => 'monthly'], 'name'],
            'bad frequency' => [['name' => 'Bad', 'frequency' => 'daily'], 'frequency'],
            'missing frequency' => [['name' => 'Bad'], 'frequency'],
            'day above 27' => [['name' => 'Bad', 'frequency' => 'semi_monthly', 'first_cutoff_end_day' => '28'], 'first_cutoff_end_day'],
            'day zero' => [['name' => 'Bad', 'frequency' => 'semi_monthly', 'first_cutoff_end_day' => '0'], 'first_cutoff_end_day'],
            'day text' => [['name' => 'Bad', 'frequency' => 'semi_monthly', 'first_cutoff_end_day' => 'abc'], 'first_cutoff_end_day'],
            'missing day' => [['name' => 'Bad', 'frequency' => 'semi_monthly'], 'first_cutoff_end_day'],
            'weekday zero' => [['name' => 'Bad', 'frequency' => 'weekly', 'pay_weekday' => '0'], 'pay_weekday'],
            'weekday eight' => [['name' => 'Bad', 'frequency' => 'weekly', 'pay_weekday' => '8'], 'pay_weekday'],
            'missing weekday' => [['name' => 'Bad', 'frequency' => 'weekly'], 'pay_weekday'],
        ];

        foreach ($invalidCases as $caseName => [$payload, $errorKey]) {
            $this->withToken($this->hrToken)->postJson(self::PAY_SCHEDULES_URL, $payload)->assertUnprocessable()->assertJsonValidationErrors($errorKey);
            $this->assertSame(1, PaySchedule::count(), $caseName);
        }
    }

    public function test_duplicate_name_is_rejected_ignoring_case(): void
    {
        $this->withToken($this->hrToken)
            ->postJson(self::PAY_SCHEDULES_URL, ['name' => 'SEMI-MONTHLY', 'frequency' => 'monthly'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', StoreDepartmentRequest::NAME_TAKEN_MESSAGE);
        $otherSchedule = PaySchedule::factory()->create();
        $this->withToken($this->hrToken)
            ->putJson(self::PAY_SCHEDULES_URL.'/'.$otherSchedule->id, ['name' => 'semi-monthly', 'frequency' => 'semi_monthly', 'first_cutoff_end_day' => 15])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_update_keeps_its_own_name_and_leaves_periods_untouched(): void
    {
        $schedule = PaySchedule::factory()->create(['name' => 'Own Name']);
        $period = PayPeriod::factory()->create(['pay_schedule_id' => $schedule->id]);

        $this->withToken($this->hrToken)
            ->putJson(self::PAY_SCHEDULES_URL.'/'.$schedule->id, ['name' => 'own name', 'frequency' => 'semi_monthly', 'first_cutoff_end_day' => 15])
            ->assertOk()
            ->assertJsonPath('pay_schedule.name', 'own name');
        $this->assertSame(1, $schedule->periods()->count());
        $this->assertSame($period->start_date->toDateString(), $schedule->periods()->first()->start_date->toDateString());
    }

    public function test_deactivate_and_reactivate_change_only_the_active_flag(): void
    {
        $schedule = PaySchedule::factory()->create();

        $this->withToken($this->hrToken)->putJson(self::PAY_SCHEDULES_URL.'/'.$schedule->id.'/deactivate')->assertOk()->assertJsonPath('pay_schedule.is_active', false);
        $this->withToken($this->hrToken)->putJson(self::PAY_SCHEDULES_URL.'/'.$schedule->id.'/reactivate')->assertOk()->assertJsonPath('pay_schedule.is_active', true);
        $this->withToken($this->hrToken)->putJson(self::PAY_SCHEDULES_URL.'/'.self::MISSING_ID.'/deactivate')->assertNotFound();
    }

    public function test_deleting_an_unused_schedule_removes_its_open_periods(): void
    {
        $schedule = PaySchedule::factory()->create();
        PayPeriod::factory()->count(2)->create(['pay_schedule_id' => $schedule->id]);

        $this->withToken($this->hrToken)->deleteJson(self::PAY_SCHEDULES_URL.'/'.$schedule->id)->assertNoContent();

        $this->assertDatabaseMissing('pay_schedules', ['id' => $schedule->id]);
        $this->assertSame(0, PayPeriod::count());
        $this->withToken($this->hrToken)->deleteJson(self::PAY_SCHEDULES_URL.'/'.self::MISSING_ID)->assertNotFound();
    }

    public function test_delete_is_refused_with_an_assignment_or_a_period_in_payroll(): void
    {
        $assignedSchedule = PaySchedule::factory()->create();
        $this->createAssignedEmployee($assignedSchedule);
        $payrollSchedule = PaySchedule::factory()->create();
        PayPeriod::factory()->inPayroll()->create(['pay_schedule_id' => $payrollSchedule->id]);

        foreach ([$assignedSchedule, $payrollSchedule] as $usedSchedule) {
            $this->withToken($this->hrToken)->deleteJson(self::PAY_SCHEDULES_URL.'/'.$usedSchedule->id)
                ->assertUnprocessable()
                ->assertExactJson(['message' => PayScheduleController::USED_DELETE_MESSAGE]);
            $this->assertDatabaseHas('pay_schedules', ['id' => $usedSchedule->id]);
        }

        $this->assertSame(1, $payrollSchedule->periods()->count());
        $this->assertTrue(Employee::exists());
    }

    public function test_frequencies_are_a_subset_of_the_withholding_tax_frequencies(): void
    {
        $this->assertSame([], array_diff(PaySchedule::FREQUENCIES, WithholdingTaxBracket::FREQUENCIES));
    }

    public function test_rules_are_locked_once_the_schedule_has_a_period(): void
    {
        $semiSchedule = PaySchedule::factory()->create(['name' => 'Locked Semi']);
        $weeklySchedule = PaySchedule::factory()->weekly(5)->create(['name' => 'Locked Weekly']);
        PayPeriod::factory()->create(['pay_schedule_id' => $semiSchedule->id]);
        PayPeriod::factory()->create(['pay_schedule_id' => $weeklySchedule->id]);
        $semiUrl = self::PAY_SCHEDULES_URL.'/'.$semiSchedule->id;
        $lockedMessage = ['message' => PayScheduleController::RULES_LOCKED_MESSAGE];

        $this->withToken($this->hrToken)->putJson($semiUrl, ['name' => 'Locked Semi', 'frequency' => 'semi_monthly', 'first_cutoff_end_day' => 10])->assertUnprocessable()->assertExactJson($lockedMessage);
        $this->withToken($this->hrToken)->putJson($semiUrl, ['name' => 'Locked Semi', 'frequency' => 'weekly', 'pay_weekday' => 5])->assertUnprocessable()->assertExactJson($lockedMessage);
        $this->withToken($this->hrToken)->putJson(self::PAY_SCHEDULES_URL.'/'.$weeklySchedule->id, ['name' => 'Locked Weekly', 'frequency' => 'weekly', 'pay_weekday' => 4])->assertUnprocessable()->assertExactJson($lockedMessage);

        $this->assertSame(15, $semiSchedule->refresh()->first_cutoff_end_day);
        $this->assertSame(5, $weeklySchedule->refresh()->pay_weekday);
        $this->withToken($this->hrToken)
            ->putJson($semiUrl, ['name' => 'Renamed Semi', 'frequency' => 'semi_monthly', 'first_cutoff_end_day' => '15'])
            ->assertOk()
            ->assertJsonPath('pay_schedule.name', 'Renamed Semi')
            ->assertJsonPath('pay_schedule.has_periods', true);
    }

    public function test_rules_change_freely_while_the_schedule_has_no_period(): void
    {
        $schedule = PaySchedule::factory()->create();

        $this->withToken($this->hrToken)
            ->putJson(self::PAY_SCHEDULES_URL.'/'.$schedule->id, ['name' => $schedule->name, 'frequency' => 'weekly', 'pay_weekday' => 3])
            ->assertOk()
            ->assertJsonPath('pay_schedule.frequency', 'weekly')
            ->assertJsonPath('pay_schedule.first_cutoff_end_day', null)
            ->assertJsonPath('pay_schedule.pay_weekday', 3);
    }

    public function test_a_schedule_whose_open_period_has_a_cancelled_run_cannot_be_deleted(): void
    {
        $schedule = PaySchedule::factory()->create();
        $period = PayPeriod::factory()->create(['pay_schedule_id' => $schedule->id]);
        PayrollRun::factory()->regular($period)->cancelled()->create();

        $this->withToken($this->hrToken)->deleteJson(self::PAY_SCHEDULES_URL.'/'.$schedule->id)
            ->assertUnprocessable()
            ->assertExactJson(['message' => PayScheduleController::USED_DELETE_MESSAGE]);

        $this->assertDatabaseHas('pay_schedules', ['id' => $schedule->id]);
        $this->assertSame(1, $schedule->periods()->count());
    }
}
