<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\BankDeposit;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BankDeposit>
 */
class BankDepositFactory extends Factory
{
    // FD- never equals a DS- number from the allocator
    private const NUMBER_PATTERN = 'FD-######';

    private const SLIP_PATTERN = 'SLIP-####';

    private const DEFAULT_CASH_AMOUNT = '100.00';

    private const ZERO_AMOUNT = '0.00';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'deposit_number' => fake()->unique()->numerify(self::NUMBER_PATTERN),
            'deposit_date' => today()->toDateString(),
            'bank_account_id' => Account::factory(),
            'slip_reference' => fake()->numerify(self::SLIP_PATTERN),
            'cash_amount' => self::DEFAULT_CASH_AMOUNT,
            'check_amount' => self::ZERO_AMOUNT,
            'amount' => self::DEFAULT_CASH_AMOUNT,
            'recorded_by' => User::factory()->accountant(),
        ];
    }

    public function voided(): static
    {
        return $this->state(fn (array $attributes) => [
            'voided_at' => now(),
            'voided_by' => User::factory()->accountant(),
            'void_reason' => 'Factory void',
        ]);
    }
}
