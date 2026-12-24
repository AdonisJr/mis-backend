<?php

namespace Database\Factories;

use App\Models\EmployerProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployerProfile>
 */
class EmployerProfileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'registered_name' => fake()->unique()->numerify('Factory School ###'),
            'address' => 'Factory Street, Factory City',
            'zip_code' => '9000',
            'tin' => fake()->numerify('900-###-###'),
            'branch_code' => '00000',
            'rdo_code' => '099',
            'sss_employer_no' => fake()->numerify('90-#######-0'),
            'philhealth_pen' => fake()->numerify('90-#########-0'),
            'pagibig_employer_id' => fake()->numerify('9000-####-####'),
            'signatory_name' => 'Factory Signatory',
            'signatory_title' => 'Factory Director',
        ];
    }
}
