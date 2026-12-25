<?php

namespace Database\Factories;

use App\Models\BenefitPlan;
use App\Models\BenefitPlanRate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BenefitPlanRate>
 */
class BenefitPlanRateFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'benefit_plan_id' => BenefitPlan::factory(),
            'effective_from' => '2020-01-01',
            'member_premium' => '1000.00',
            'dependent_premium' => '500.00',
            'employer_share_percent' => '50.00',
            'employee_share_percent' => '50.00',
        ];
    }
}
