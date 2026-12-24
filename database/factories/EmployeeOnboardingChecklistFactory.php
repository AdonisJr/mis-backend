<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeOnboardingChecklist;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeOnboardingChecklist>
 */
class EmployeeOnboardingChecklistFactory extends Factory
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
            'template_name' => 'Factory template',
        ];
    }
}
