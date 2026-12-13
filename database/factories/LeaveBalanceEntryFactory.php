<?php

namespace Database\Factories;

use App\Models\LeaveBalance;
use App\Models\LeaveBalanceEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaveBalanceEntry>
 */
class LeaveBalanceEntryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'leave_balance_id' => LeaveBalance::factory(),
            'entry_type' => LeaveBalanceEntry::TYPE_ACCRUAL,
            'entry_key' => 'accrual:2091-01',
            'amount' => '1.00',
        ];
    }
}
