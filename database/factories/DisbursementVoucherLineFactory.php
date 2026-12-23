<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\DisbursementVoucher;
use App\Models\DisbursementVoucherLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DisbursementVoucherLine>
 */
class DisbursementVoucherLineFactory extends Factory
{
    // never equals the test amounts (10000, 2500, 200)
    private const DEFAULT_AMOUNT = '1234.00';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'disbursement_voucher_id' => DisbursementVoucher::factory(),
            'account_id' => Account::factory()->state(['type' => Account::TYPE_EXPENSE, 'subtype' => Account::SUBTYPE_OPERATING_EXPENSE]),
            'description' => null,
            'amount' => self::DEFAULT_AMOUNT,
        ];
    }

    public function remittance(string $agency, string $month): static
    {
        return $this->state(fn (array $attributes) => ['remittance_agency' => $agency, 'remittance_month' => $month]);
    }
}
