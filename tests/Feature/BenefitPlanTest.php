<?php

namespace Tests\Feature;

use App\Models\BenefitEnrollment;
use App\Models\BenefitPlan;
use App\Models\BenefitPlanRate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithBenefits;
use Tests\TestCase;

class BenefitPlanTest extends TestCase
{
    use InteractsWithBenefits;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function buildUrl(BenefitPlan $plan, string $suffix = ''): string
    {
        return self::BENEFIT_PLANS_URL.'/'.$plan->id.$suffix;
    }

    /** @return array<string, string> */
    private function buildRatePayload(array $overrides = []): array
    {
        return ['effective_from' => '2030-10-01', 'member_premium' => '1600.00', 'dependent_premium' => '1300.00', 'employer_share_percent' => '50.00', 'employee_share_percent' => '50.00', ...$overrides];
    }

    public function test_the_list_is_ordered_and_filtered(): void
    {
        BenefitPlan::factory()->create(['provider' => 'Zeta', 'name' => 'A']);
        BenefitPlan::factory()->inactive()->create(['provider' => 'Alpha', 'name' => 'B']);
        BenefitPlan::factory()->create(['provider' => 'Alpha', 'name' => 'A', 'type' => BenefitPlan::TYPE_GROUP_LIFE]);

        $listResponse = $this->actAsHr()->getJson(self::BENEFIT_PLANS_URL)->assertOk();

        $this->assertSame(['Alpha A', 'Alpha B', 'Zeta A'], array_map(fn (array $row) => $row['provider'].' '.$row['name'], $listResponse->json('benefit_plans')));
        $this->assertSame(self::PLAN_KEYS, array_keys($listResponse->json('benefit_plans.0')));
        $this->actAsHr()->getJson(self::BENEFIT_PLANS_URL.'?is_active=0')->assertJsonCount(1, 'benefit_plans');
        $this->actAsHr()->getJson(self::BENEFIT_PLANS_URL.'?is_active=1')->assertJsonCount(2, 'benefit_plans');
        $this->actAsHr()->getJson(self::BENEFIT_PLANS_URL.'?type=group_life')->assertJsonCount(1, 'benefit_plans');
        $this->actAsHr()->getJson(self::BENEFIT_PLANS_URL.'?type=vision')->assertUnprocessable();
    }

    public function test_create_stores_the_plan_with_its_first_rate(): void
    {
        $response = $this->actAsHr()->postJson(self::BENEFIT_PLANS_URL, $this->buildPlanPayload())->assertCreated();

        $this->assertSame(self::PLAN_DETAIL_KEYS, array_keys($response->json('benefit_plan')));
        $this->assertSame(self::RATE_KEYS, array_keys($response->json('benefit_plan.rates.0')));
        $response->assertJsonPath('benefit_plan.current_rate.member_premium', '1500.00')
            ->assertJsonPath('benefit_plan.current_rate.employer_share_percent', '60.00')
            ->assertJsonPath('benefit_plan.active_enrollment_count', 0)
            ->assertJsonPath('benefit_plan.is_active', true)
            ->assertJsonPath('benefit_plan.coverage_period', '2030');
    }

    public function test_bad_plan_input_is_refused(): void
    {
        $rate = $this->buildPlanPayload()['rate'];

        foreach ([
            'type' => ['type' => 'vision'],
            'eligible_employment_types' => ['eligible_employment_types' => []],
            'eligible_employment_types.0' => ['eligible_employment_types' => ['volunteer']],
            'rate.member_premium' => ['rate' => [...$rate, 'member_premium' => '1500.001']],
            'rate.employer_share_percent' => ['rate' => [...$rate, 'employer_share_percent' => '100.01']],
        ] as $errorKey => $overrides) {
            $this->actAsHr()->postJson(self::BENEFIT_PLANS_URL, $this->buildPlanPayload($overrides))->assertUnprocessable()->assertJsonValidationErrors($errorKey);
        }

        $this->assertSame(0, BenefitPlan::count());
    }

    public function test_shares_that_do_not_total_100_are_refused(): void
    {
        $rate = [...$this->buildPlanPayload()['rate'], 'employee_share_percent' => '39.99'];

        $this->actAsHr()->postJson(self::BENEFIT_PLANS_URL, $this->buildPlanPayload(['rate' => $rate]))
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['rate.employee_share_percent' => [BenefitPlanRate::SHARE_TOTAL_MESSAGE]]);
    }

    public function test_provider_and_name_are_unique_ignoring_case(): void
    {
        $plan = $this->createMaxicareGold();

        $this->actAsHr()->postJson(self::BENEFIT_PLANS_URL, $this->buildPlanPayload(['provider' => 'MAXICARE', 'name' => 'gold']))
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['name' => [BenefitPlan::NAME_TAKEN_MESSAGE]]);
        $this->actAsHr()->putJson($this->buildUrl($plan), $this->buildPlanPayload(['provider' => 'maxicare']))->assertOk();
        $this->assertSame(1, BenefitPlan::count());
    }

    public function test_update_leaves_the_rates(): void
    {
        $plan = $this->createMaxicareGold();

        $this->actAsHr()->putJson($this->buildUrl($plan), $this->buildPlanPayload(['name' => 'Platinum', 'min_service_months' => 3, 'rate' => $this->buildRatePayload()]))
            ->assertOk()
            ->assertJsonPath('benefit_plan.name', 'Platinum')
            ->assertJsonPath('benefit_plan.min_service_months', 3)
            ->assertJsonCount(1, 'benefit_plan.rates')
            ->assertJsonPath('benefit_plan.rates.0.member_premium', '1500.00');
    }

    public function test_show_lists_the_rates_newest_first_and_the_rate_in_force_today(): void
    {
        $plan = $this->createMaxicareGold();
        BenefitPlanRate::factory()->create(['benefit_plan_id' => $plan->id, 'effective_from' => '2030-09-20', 'member_premium' => '1700.00']);
        BenefitPlanRate::factory()->create(['benefit_plan_id' => $plan->id, 'effective_from' => '2030-09-21', 'member_premium' => '1800.00']);

        $response = $this->actAsHr()->getJson($this->buildUrl($plan))->assertOk();

        $this->assertSame(['2030-09-21', '2030-09-20', '2020-01-01'], array_column($response->json('benefit_plan.rates'), 'effective_from'));
        $response->assertJsonPath('benefit_plan.current_rate.member_premium', '1700.00');
        $this->actAsHr()->getJson(self::BENEFIT_PLANS_URL.'/999')->assertNotFound();
    }

    public function test_a_rate_is_added_once_per_effective_date(): void
    {
        $plan = $this->createMaxicareGold();

        $this->actAsHr()->postJson($this->buildUrl($plan, '/rates'), $this->buildRatePayload())->assertCreated()->assertJsonCount(2, 'benefit_plan.rates');
        $this->actAsHr()->postJson($this->buildUrl($plan, '/rates'), $this->buildRatePayload())
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['effective_from' => [BenefitPlanRate::DUPLICATE_DATE_MESSAGE]]);
        $this->actAsHr()->postJson($this->buildUrl($plan, '/rates'), $this->buildRatePayload(['effective_from' => '2030-11-01', 'employee_share_percent' => '49.00']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employee_share_percent');
        $this->assertSame(2, $plan->rates()->count());
    }

    public function test_deactivate_is_refused_while_an_enrollment_is_in_force(): void
    {
        $plan = $this->createMaxicareGold();
        $enrollment = BenefitEnrollment::factory()->create(['benefit_plan_id' => $plan->id]);
        $refusal = ['message' => BenefitPlan::ACTIVE_ENROLLMENTS_MESSAGE];

        $this->actAsHr()->putJson($this->buildUrl($plan, '/deactivate'))->assertUnprocessable()->assertExactJson($refusal);
        $enrollment->forceFill(['status' => 'ended', 'end_date' => '2030-10-31'])->save();
        $this->actAsHr()->putJson($this->buildUrl($plan, '/deactivate'))->assertUnprocessable()->assertExactJson($refusal);
        $enrollment->forceFill(['end_date' => '2030-09-19'])->save();
        $this->actAsHr()->putJson($this->buildUrl($plan, '/deactivate'))->assertOk()->assertJsonPath('benefit_plan.is_active', false);
        $this->actAsHr()->putJson($this->buildUrl($plan, '/reactivate'))->assertOk()->assertJsonPath('benefit_plan.is_active', true);
    }

    public function test_only_a_plan_without_enrollments_is_deleted(): void
    {
        $unused = $this->createMaxicareGold();
        $used = BenefitPlan::factory()->withRate()->create();
        BenefitEnrollment::factory()->ended('2030-01-31')->create(['benefit_plan_id' => $used->id]);

        $this->actAsHr()->deleteJson($this->buildUrl($unused))->assertNoContent();
        $this->actAsHr()->deleteJson($this->buildUrl($used))->assertUnprocessable()->assertExactJson(['message' => BenefitPlan::USED_DELETE_MESSAGE]);
        $this->assertSame([$used->id], BenefitPlanRate::pluck('benefit_plan_id')->all());
    }
}
