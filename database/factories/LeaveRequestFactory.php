<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaveRequest>
 */
class LeaveRequestFactory extends Factory
{
    private const DATE = '2091-01-02';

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
            'start_date' => self::DATE,
            'end_date' => self::DATE,
            'days' => '1.00',
            'days_by_year' => [2091 => '1.00'],
            'is_paid' => true,
            'reason' => 'Factory leave',
            'requested_by_user_id' => User::factory(),
        ];
    }

    public function approved(): static
    {
        return $this->state(fn (array $attributes) => ['status' => LeaveRequest::STATUS_APPROVED, 'decided_by_user_id' => User::factory(), 'decided_at' => now()]);
    }

    public function rejected(): static
    {
        return $this->state(fn (array $attributes) => ['status' => LeaveRequest::STATUS_REJECTED, 'decided_by_user_id' => User::factory(), 'decided_at' => now()]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes) => ['status' => LeaveRequest::STATUS_CANCELLED, 'cancelled_by_user_id' => User::factory(), 'cancelled_at' => now()]);
    }
}
