<?php

namespace Database\Factories;

use App\Models\LeaveType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaveType>
 */
class LeaveTypeFactory extends Factory
{
    // never collide with the seeded codes (SIL...LWOP) or seeded names
    private const CODE_PATTERN = 'FLT###';

    private const NAME_PATTERN = 'Factory Leave ###';

    private const ACCRUAL_START = '2020-01-01';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->numerify(self::CODE_PATTERN),
            'name' => fake()->unique()->numerify(self::NAME_PATTERN),
            'is_paid' => true,
            'is_half_day_allowed' => true,
            'requires_confirmation' => false,
            'min_service_months' => 0,
            'accrual_method' => LeaveType::ACCRUAL_NONE,
            'accrual_starts_on' => self::ACCRUAL_START,
            'is_carry_over_allowed' => false,
        ];
    }

    public function monthly(string $days = '1.25'): static
    {
        return $this->state(fn (array $attributes) => ['accrual_method' => LeaveType::ACCRUAL_MONTHLY, 'accrual_days' => $days]);
    }

    public function yearly(string $days = '5.00'): static
    {
        return $this->state(fn (array $attributes) => ['accrual_method' => LeaveType::ACCRUAL_YEARLY, 'accrual_days' => $days]);
    }

    public function unpaid(): static
    {
        return $this->state(fn (array $attributes) => ['is_paid' => false]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }

    public function carryOver(?string $maxDays = null): static
    {
        return $this->state(fn (array $attributes) => ['is_carry_over_allowed' => true, 'carry_over_max_days' => $maxDays]);
    }

    public function perRequest(string $maxDays): static
    {
        return $this->state(fn (array $attributes) => ['max_days_per_request' => $maxDays]);
    }

    public function statutory(): static
    {
        return $this->state(fn (array $attributes) => ['is_statutory' => true]);
    }
}
