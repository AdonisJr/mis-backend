<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\PayItemType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayItemType>
 */
class PayItemTypeFactory extends Factory
{
    // never collide with the seeded catalog codes and names
    private const CODE_PATTERN = 'FPIT_###';

    private const NAME_PATTERN = 'Factory Item ###';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => PayItemType::KIND_EARNING,
            'code' => fake()->unique()->numerify(self::CODE_PATTERN),
            'name' => fake()->unique()->numerify(self::NAME_PATTERN),
            'taxable' => PayItemType::TAXABLE_YES,
            'is_thirteenth_month_basic' => false,
            'is_sss_base' => false,
            'is_philhealth_base' => false,
            'is_pagibig_base' => false,
            'account_id' => Account::factory()->state(['type' => Account::TYPE_EXPENSE, 'subtype' => Account::SUBTYPE_OPERATING_EXPENSE]),
        ];
    }

    public function deduction(): static
    {
        return $this->state(fn (array $attributes) => [
            'kind' => PayItemType::KIND_DEDUCTION,
            'account_id' => Account::factory()->state(['type' => Account::TYPE_LIABILITY, 'subtype' => Account::SUBTYPE_CURRENT_LIABILITY]),
        ]);
    }

    public function system(): static
    {
        return $this->state(fn (array $attributes) => ['is_system' => true]);
    }
}
