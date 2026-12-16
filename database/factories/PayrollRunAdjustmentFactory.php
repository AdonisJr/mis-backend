<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\PayItemType;
use App\Models\PayrollRun;
use App\Models\PayrollRunAdjustment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayrollRunAdjustment>
 */
class PayrollRunAdjustmentFactory extends Factory
{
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
            'pay_item_type_id' => PayItemType::factory(),
            'amount' => '500.00',
            'reason' => 'Factory adjustment',
            'created_by' => User::factory(),
        ];
    }
}
