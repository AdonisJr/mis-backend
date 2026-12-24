<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeChangeRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeChangeRequest>
 */
class EmployeeChangeRequestFactory extends Factory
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
            'requested_values' => ['contact' => fake()->unique()->numerify('0999#######')],
            'reason' => null,
            'requested_by_user_id' => User::factory(),
        ];
    }

    public function approved(): static
    {
        return $this->state(fn (array $attributes) => ['status' => EmployeeChangeRequest::STATUS_APPROVED, 'decided_by_user_id' => User::factory(), 'decided_at' => now()]);
    }

    public function rejected(): static
    {
        return $this->state(fn (array $attributes) => ['status' => EmployeeChangeRequest::STATUS_REJECTED, 'decided_by_user_id' => User::factory(), 'decided_at' => now()]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes) => ['status' => EmployeeChangeRequest::STATUS_CANCELLED, 'cancelled_at' => now()]);
    }
}
