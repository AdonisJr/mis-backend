<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\PreviousEmployerIncome;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PreviousEmployerIncome>
 */
class PreviousEmployerIncomeFactory extends Factory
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
            'year' => fake()->unique()->numberBetween(2060, 2080),
            'employer_name' => fake()->unique()->numerify('Factory Employer ###'),
            'employer_tin' => null,
            'taxable_compensation' => '100000.00',
            'non_taxable_compensation' => '0.00',
            'tax_withheld' => '5000.00',
            'created_by' => User::factory(),
        ];
    }
}
