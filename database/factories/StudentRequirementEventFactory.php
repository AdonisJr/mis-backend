<?php

namespace Database\Factories;

use App\Models\StudentRequirement;
use App\Models\StudentRequirementEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StudentRequirementEvent>
 */
class StudentRequirementEventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_requirement_id' => StudentRequirement::factory(),
            'user_id' => User::factory()->registrar(),
            'old_status' => StudentRequirement::STATUS_PENDING,
            'new_status' => StudentRequirement::STATUS_SUBMITTED,
            'changed_fields' => [],
        ];
    }
}
