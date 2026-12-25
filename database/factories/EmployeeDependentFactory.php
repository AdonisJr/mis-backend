<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeDependent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeDependent>
 */
class EmployeeDependentFactory extends Factory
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
            'last_name' => 'Factory Dependent',
            'first_name' => fake()->unique()->numerify('Kin ###'),
            'relationship' => 'child',
            'birth_date' => '2015-06-01',
            'sex' => 'female',
            'is_pwd' => false,
        ];
    }

    public function spouse(): static
    {
        return $this->state(fn (array $attributes) => ['relationship' => 'spouse']);
    }
}
