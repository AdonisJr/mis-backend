<?php

namespace Database\Factories;

use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanPayment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeLoanPayment>
 */
class EmployeeLoanPaymentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_loan_id' => EmployeeLoan::factory(),
            'amount' => '1000.00',
            'source' => EmployeeLoanPayment::SOURCE_MANUAL_ADJUSTMENT,
            'reason' => 'Factory adjustment',
            'paid_on' => '2091-01-15',
        ];
    }

    public function payroll(): static
    {
        return $this->state(fn (array $attributes) => ['source' => EmployeeLoanPayment::SOURCE_PAYROLL, 'reason' => null]);
    }
}
