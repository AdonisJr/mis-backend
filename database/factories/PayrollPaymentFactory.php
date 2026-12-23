<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayrollPayment>
 */
class PayrollPaymentFactory extends Factory
{
    private const REFERENCE_PATTERN = 'FPP-####';

    private const DEFAULT_BANK_CODE = '1020';

    private const ZERO_AMOUNT = '0.00';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'payroll_run_id' => PayrollRun::factory()->posted(),
            'scope' => PayrollPayment::SCOPE_RUN,
            'payment_date' => '2091-02-15',
            'bank_account_id' => Account::where('code', self::DEFAULT_BANK_CODE)->value('id'),
            'bank_reference' => fake()->numerify(self::REFERENCE_PATTERN),
            'line_count' => 0,
            'amount' => self::ZERO_AMOUNT,
            'recorded_by' => User::factory(),
        ];
    }
}
