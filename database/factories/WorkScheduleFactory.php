<?php

namespace Database\Factories;

use App\Models\WorkSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorkSchedule>
 */
class WorkScheduleFactory extends Factory
{
    // never collide with the seeded Regular name or the fixed test names
    private const NAME_PATTERN = 'Factory Shift ###';

    private const WORK_WEEKDAYS = [1, 2, 3, 4, 5];

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->numerify(self::NAME_PATTERN),
            'break_minutes' => 60,
            'grace_minutes' => 15,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (WorkSchedule $schedule) {
            foreach (self::WORK_WEEKDAYS as $weekday) {
                $schedule->days()->create(['weekday' => $weekday, 'start_time' => '08:00:00', 'end_time' => '17:00:00']);
            }
        });
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }
}
