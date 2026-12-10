<?php

namespace Database\Factories;

use App\Models\RequirementType;
use App\Models\Student;
use App\Models\StudentRequirement;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StudentRequirement>
 */
class StudentRequirementFactory extends Factory
{
    private const SUBMITTED_DATE = '2030-06-15';

    private const WAIVE_REMARK = 'Waived by principal';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_id' => Student::factory(),
            'requirement_type_id' => RequirementType::factory(),
            'status' => StudentRequirement::STATUS_PENDING,
        ];
    }

    public function submitted(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => StudentRequirement::STATUS_SUBMITTED,
            'date_submitted' => self::SUBMITTED_DATE,
            'received_by_user_id' => User::factory()->registrar(),
        ]);
    }

    public function waived(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => StudentRequirement::STATUS_WAIVED,
            'remarks' => self::WAIVE_REMARK,
        ]);
    }
}
