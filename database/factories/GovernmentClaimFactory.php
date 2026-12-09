<?php

namespace Database\Factories;

use App\Models\DiscountType;
use App\Models\GovernmentClaim;
use App\Models\SchoolYear;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GovernmentClaim>
 */
class GovernmentClaimFactory extends Factory
{
    // FC- never equals a GC- number from the allocator
    private const NUMBER_PATTERN = 'FC-######';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'claim_number' => fake()->unique()->numerify(self::NUMBER_PATTERN),
            'school_year_id' => SchoolYear::factory(),
            'discount_type_id' => DiscountType::factory()->government(),
            // 2019 dates never collide with the 2030 dates the tests freeze
            'claim_date' => fake()->dateTimeBetween('2019-01-01', '2019-12-31')->format('Y-m-d'),
            'status' => GovernmentClaim::STATUS_DRAFT,
            'created_by' => User::factory()->accountant(),
        ];
    }

    public function submitted(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => GovernmentClaim::STATUS_SUBMITTED,
            'submitted_at' => now(),
            'submitted_by' => $attributes['created_by'],
        ]);
    }

    public function settled(): static
    {
        return $this->submitted()->state(fn (array $attributes) => [
            'status' => GovernmentClaim::STATUS_SETTLED,
            'settled_at' => now(),
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => GovernmentClaim::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancelled_by' => $attributes['created_by'],
        ]);
    }
}
