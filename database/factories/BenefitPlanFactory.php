<?php

namespace Database\Factories;

use App\Models\BenefitPlan;
use App\Models\BenefitPlanRate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BenefitPlan>
 */
class BenefitPlanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => BenefitPlan::TYPE_HMO,
            'provider' => fake()->unique()->numerify('Factory Provider ###'),
            'name' => 'Factory Tier',
            'coverage_period' => null,
            'eligible_employment_types' => ['regular'],
            'min_service_months' => 0,
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }

    /** @param array<string, string> $rateFields */
    public function withRate(array $rateFields = []): static
    {
        return $this->afterCreating(function (BenefitPlan $plan) use ($rateFields) {
            BenefitPlanRate::factory()->create([...$rateFields, 'benefit_plan_id' => $plan->id]);
        });
    }
}
