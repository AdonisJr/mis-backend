<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmploymentContract;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmploymentContract>
 */
class EmploymentContractFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // dates stay in 2019 so a default contract never falls inside an expiring window
        return [
            'employee_id' => Employee::factory(),
            'contract_type' => 'contractual',
            'position_id' => null,
            'start_date' => '2019-06-01',
            'end_date' => '2019-12-31',
            'rate_at_signing' => '15000.00',
            'remarks' => null,
            'file_path' => 'hr/factory/'.fake()->unique()->numerify('file-####').'.pdf',
            'file_name' => 'factory.pdf',
            'file_mime' => 'application/pdf',
            'file_size' => 1024,
            'uploaded_by_user_id' => User::factory(),
        ];
    }
}
