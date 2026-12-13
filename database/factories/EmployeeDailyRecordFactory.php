<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeDailyRecord;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeDailyRecord>
 */
class EmployeeDailyRecordFactory extends Factory
{
    // the date is written as the plain Y-m-d string, the same form the builder upserts
    private const DATE = '2091-01-01';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'date' => self::DATE,
            'status' => EmployeeDailyRecord::STATUS_PRESENT,
            'first_in' => '07:30:00',
            'last_out' => '16:30:00',
        ];
    }
}
