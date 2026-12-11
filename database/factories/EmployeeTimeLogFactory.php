<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeTimeLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeTimeLog>
 */
class EmployeeTimeLogFactory extends Factory
{
    // 2091 never collides with the 2030 dates the tests travel through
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
            'scanned_at' => self::DATE.' 07:00:00',
            'direction' => EmployeeTimeLog::DIRECTION_IN,
        ];
    }
}
