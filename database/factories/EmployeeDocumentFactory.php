<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\HrDocumentType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeDocument>
 */
class EmployeeDocumentFactory extends Factory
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
            'hr_document_type_id' => HrDocumentType::factory(),
            'issue_date' => null,
            'expiry_date' => null,
            'remarks' => null,
            'file_path' => 'hr/factory/'.fake()->unique()->numerify('file-####').'.pdf',
            'file_name' => 'factory.pdf',
            'file_mime' => 'application/pdf',
            'file_size' => 1024,
            'uploaded_by_user_id' => User::factory(),
        ];
    }
}
