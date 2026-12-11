<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\TimeCorrection;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TimeCorrection>
 */
class TimeCorrectionFactory extends Factory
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
            'date' => '2091-01-02',
            'time_in' => '07:30:00',
            'time_out' => '16:30:00',
            'reason' => 'Factory correction',
            'requested_by_user_id' => User::factory(),
        ];
    }

    public function approved(): static
    {
        return $this->state(fn (array $attributes) => ['status' => TimeCorrection::STATUS_APPROVED, 'decided_by_user_id' => User::factory(), 'decided_at' => now()]);
    }

    public function rejected(): static
    {
        return $this->state(fn (array $attributes) => ['status' => TimeCorrection::STATUS_REJECTED, 'decided_by_user_id' => User::factory(), 'decided_at' => now()]);
    }
}
