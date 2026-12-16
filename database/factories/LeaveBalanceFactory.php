<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaveBalance>
 */
class LeaveBalanceFactory extends Factory
{
    private const YEAR = 2091;

    private const ZERO = '0.00';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'leave_type_id' => LeaveType::factory(),
            'year' => self::YEAR,
            'carried_in' => self::ZERO,
            'accrued' => self::ZERO,
            'adjusted' => self::ZERO,
            'used' => self::ZERO,
            'carried_out' => self::ZERO,
            'expired' => self::ZERO,
        ];
    }

    public function withAccrued(string $days): static
    {
        return $this->state(fn (array $attributes) => ['accrued' => $days]);
    }
}
