<?php

namespace Database\Factories;

use App\Models\AttendanceScan;
use App\Models\StudentAttendance;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendanceScan>
 */
class AttendanceScanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_attendance_id' => StudentAttendance::factory(),
            'student_id' => fn (array $attributes) => StudentAttendance::findOrFail($attributes['student_attendance_id'])->student_id,
            'school_year_id' => fn (array $attributes) => StudentAttendance::findOrFail($attributes['student_attendance_id'])->school_year_id,
            'date' => fn (array $attributes) => StudentAttendance::findOrFail($attributes['student_attendance_id'])->date->toDateString(),
            'scanned_at' => fn (array $attributes) => $attributes['date'].' 07:00:00',
            'direction' => AttendanceScan::DIRECTION_IN,
        ];
    }

    public function out(): static
    {
        return $this->state(fn () => [
            'direction' => AttendanceScan::DIRECTION_OUT,
            'scanned_at' => fn (array $resolved) => $resolved['date'].' 16:00:00',
        ]);
    }
}
