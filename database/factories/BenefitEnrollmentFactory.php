<?php

namespace Database\Factories;

use App\Models\BenefitEnrollment;
use App\Models\BenefitPlan;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BenefitEnrollment>
 */
class BenefitEnrollmentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'benefit_plan_id' => BenefitPlan::factory()->withRate(),
            'member_no' => null,
            'effective_date' => '2030-01-01',
            'status' => BenefitEnrollment::STATUS_ACTIVE,
        ];
    }

    public function ended(string $endDate): static
    {
        return $this->state(fn (array $attributes) => ['status' => BenefitEnrollment::STATUS_ENDED, 'end_date' => $endDate]);
    }
}
