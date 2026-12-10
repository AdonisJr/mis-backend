<?php

namespace Database\Factories;

use App\Models\AccountingPeriod;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AccountingPeriod>
 */
class AccountingPeriodFactory extends Factory
{
    private const FIRST_YEAR = 2010;

    // 120 unique slots: 2010-2019, never the 2029-2031 years the tests use
    private const SLOT_COUNT = 120;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $slot = fake()->unique()->numberBetween(0, self::SLOT_COUNT - 1);

        return [
            'year' => self::FIRST_YEAR + intdiv($slot, AccountingPeriod::MONTHS_PER_YEAR),
            'month' => $slot % AccountingPeriod::MONTHS_PER_YEAR + 1,
            'status' => AccountingPeriod::STATUS_OPEN,
        ];
    }

    public function closed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => AccountingPeriod::STATUS_CLOSED,
            'closed_by' => User::factory()->admin(),
            'closed_at' => now(),
        ]);
    }
}
