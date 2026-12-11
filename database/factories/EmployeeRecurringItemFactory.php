<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeRecurringItem;
use App\Models\PayItemType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeRecurringItem>
 */
class EmployeeRecurringItemFactory extends Factory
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
            'pay_item_type_id' => PayItemType::factory(),
            'amount' => '1000.00',
            'amount_basis' => EmployeeRecurringItem::AMOUNT_BASIS_PER_PERIOD,
            'start_date' => '2091-01-01',
            'end_date' => null,
            'cutoff' => EmployeeRecurringItem::CUTOFF_EVERY,
        ];
    }
}
