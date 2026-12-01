<?php

namespace Database\Factories;

use App\Models\User;
use App\Notifications\AttendanceScanNotification;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Notifications\DatabaseNotification;

/**
 * @extends Factory<DatabaseNotification>
 */
class DatabaseNotificationFactory extends Factory
{
    protected $model = DatabaseNotification::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'id' => fake()->uuid(),
            'type' => AttendanceScanNotification::class,
            'notifiable_type' => (new User)->getMorphClass(),
            'notifiable_id' => User::factory(),
            'data' => [
                'title' => AttendanceScanNotification::TITLE,
                'body' => 'Factory Student timed IN at 7:00 AM on Jan 1, 2100',
                'student_id' => fake()->numberBetween(900000, 999999),
                'date' => '2100-01-01',
                'scan_id' => fake()->numberBetween(900000, 999999),
            ],
            'read_at' => null,
        ];
    }

    public function read(): static
    {
        return $this->state(fn () => ['read_at' => now()]);
    }
}
