<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\DisbursementVoucher;
use App\Models\Payee;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DisbursementVoucher>
 */
class DisbursementVoucherFactory extends Factory
{
    // never starts with DV-, the series the allocator issues
    private const NUMBER_PATTERN = 'FV-######';

    private const CHECK_NUMBER_PATTERN = 'FK-####';

    // 2019 dates never collide with the 2030 dates the tests use
    private const RELEASE_DATE = '2019-12-20';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'voucher_number' => null,
            'status' => DisbursementVoucher::STATUS_DRAFT,
            'payee_id' => Payee::factory(),
            'voucher_date' => fake()->dateTimeBetween('2019-01-01', '2019-12-31')->format('Y-m-d'),
            'particulars' => 'Factory particulars',
            'payment_method' => DisbursementVoucher::METHOD_CHECK,
            'source_account_id' => Account::factory(),
            'withholding_tax_amount' => '0.00',
            'prepared_by' => User::factory()->accountant(),
        ];
    }

    public function approved(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => DisbursementVoucher::STATUS_APPROVED,
            'voucher_number' => fake()->unique()->numerify(self::NUMBER_PATTERN),
            'approved_by' => User::factory()->admin(),
            'approved_at' => now(),
        ]);
    }

    public function released(): static
    {
        return $this->approved()->state(fn (array $attributes) => [
            'status' => DisbursementVoucher::STATUS_RELEASED,
            'release_date' => self::RELEASE_DATE,
            'released_by' => User::factory()->accountant(),
            'released_at' => now(),
            'check_number' => fake()->numerify(self::CHECK_NUMBER_PATTERN),
            'check_date' => self::RELEASE_DATE,
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => DisbursementVoucher::STATUS_CANCELLED,
            'cancelled_by' => User::factory()->accountant(),
            'cancelled_at' => now(),
        ]);
    }

    public function voided(): static
    {
        return $this->released()->state(fn (array $attributes) => [
            'status' => DisbursementVoucher::STATUS_VOIDED,
            'voided_by' => User::factory()->accountant(),
            'voided_at' => now(),
            'void_reason' => 'Factory void',
        ]);
    }
}
