<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\PayItemType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeLoan>
 */
class EmployeeLoanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'pay_item_type_id' => PayItemType::factory()->deduction(),
            'principal' => '10000.00',
            'amortization' => '3000.00',
            'balance' => '10000.00',
            'start_date' => '2091-01-01',
            'status' => EmployeeLoan::STATUS_ACTIVE,
        ];
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes) => ['status' => EmployeeLoan::STATUS_CANCELLED, 'cancelled_at' => now()]);
    }

    public function paid(): static
    {
        return $this->state(fn (array $attributes) => ['status' => EmployeeLoan::STATUS_PAID, 'balance' => '0.00']);
    }
}
