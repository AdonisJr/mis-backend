<?php

namespace Database\Factories;

use App\Models\EmployeeLoan;
use App\Models\EmployeeRecurringItem;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayrollRunItem>
 */
class PayrollRunItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'payroll_run_line_id' => PayrollRunLine::factory(),
            'kind' => PayrollRunItem::KIND_EARNING,
            'source' => PayrollRunItem::SOURCE_COMPUTED,
            'code' => fake()->unique()->numerify('FRI_###'),
            'name' => 'Factory run item',
            'amount' => '100.00',
            'deferred_amount' => '0.00',
        ];
    }

    public function loan(EmployeeLoan $loan): static
    {
        return $this->state(fn (array $attributes) => [
            'kind' => PayrollRunItem::KIND_DEDUCTION,
            'source' => PayrollRunItem::SOURCE_LOAN,
            'pay_item_type_id' => $loan->pay_item_type_id,
            'employee_loan_id' => $loan->id,
            'amount' => $loan->amortization,
        ]);
    }

    public function recurring(EmployeeRecurringItem $item): static
    {
        return $this->state(fn (array $attributes) => [
            'kind' => $item->payItemType->kind,
            'source' => PayrollRunItem::SOURCE_RECURRING,
            'pay_item_type_id' => $item->pay_item_type_id,
            'employee_recurring_item_id' => $item->id,
            'amount' => $item->amount,
        ]);
    }
}
