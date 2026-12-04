<?php

namespace Database\Factories;

use App\Models\CashierCloseout;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CashierCloseout>
 */
class CashierCloseoutFactory extends Factory
{
    private const ZERO_AMOUNT = '0.00';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'cashier_id' => User::factory()->cashier(),
            // 2019 dates never collide with the 2030 business dates the tests use
            'business_date' => fake()->unique()->dateTimeBetween('2019-01-01', '2019-12-31')->format('Y-m-d'),
            'status' => CashierCloseout::STATUS_DRAFT,
            'counted_cash_total' => self::ZERO_AMOUNT,
            'counted_check_total' => self::ZERO_AMOUNT,
        ];
    }

    public function submitted(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CashierCloseout::STATUS_SUBMITTED,
            'expected_snapshot' => array_fill_keys(Payment::METHODS, ['count' => 0, 'total' => self::ZERO_AMOUNT]),
            'over_short' => self::ZERO_AMOUNT,
            'submitted_at' => now(),
            'submitted_by' => $attributes['cashier_id'],
        ]);
    }

    public function verified(): static
    {
        return $this->submitted()->state(fn (array $attributes) => [
            'status' => CashierCloseout::STATUS_VERIFIED,
            'verified_at' => now(),
            'verified_by' => User::factory()->accountant(),
        ]);
    }
}
