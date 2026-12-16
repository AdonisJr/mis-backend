<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayrollRunLine>
 */
class PayrollRunLineFactory extends Factory
{
    private const FIXED_FINGERPRINT = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'payroll_run_id' => PayrollRun::factory(),
            'employee_id' => Employee::factory(),
            'employee_no' => fake()->unique()->numerify('FLN-####'),
            'last_name' => fake()->lastName(),
            'first_name' => fake()->firstName(),
            'factor' => 261,
            'gross_pay' => '0.00',
            'taxable_pay' => '0.00',
            'employee_shares' => '0.00',
            'withholding_tax' => '0.00',
            'deductions' => '0.00',
            'deferred' => '0.00',
            'net_pay' => '0.00',
            'employer_shares' => '0.00',
            'warnings' => [],
            'blockers' => [],
            'fingerprint' => self::FIXED_FINGERPRINT,
        ];
    }
}
