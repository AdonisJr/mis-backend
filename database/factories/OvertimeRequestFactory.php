<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OvertimeRequest>
 */
class OvertimeRequestFactory extends Factory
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
            'hours' => '1.00',
            'reason' => 'Factory overtime',
            'requested_by_user_id' => User::factory(),
        ];
    }

    public function approved(): static
    {
        return $this->state(fn (array $attributes) => ['status' => OvertimeRequest::STATUS_APPROVED, 'decided_by_user_id' => User::factory(), 'decided_at' => now()]);
    }

    public function rejected(): static
    {
        return $this->state(fn (array $attributes) => ['status' => OvertimeRequest::STATUS_REJECTED, 'decided_by_user_id' => User::factory(), 'decided_at' => now()]);
    }
}
