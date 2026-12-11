<?php

namespace Database\Factories;

use App\Models\PaySchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaySchedule>
 */
class PayScheduleFactory extends Factory
{
    // never collide with the seeded Semi-monthly name or the fixed test names
    private const NAME_PATTERN = 'Factory Schedule ###';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->numerify(self::NAME_PATTERN),
            'frequency' => PaySchedule::FREQUENCY_SEMI_MONTHLY,
            'first_cutoff_end_day' => PaySchedule::DEFAULT_FIRST_CUTOFF_END_DAY,
            'pay_weekday' => null,
        ];
    }

    public function monthly(): static
    {
        return $this->state(fn (array $attributes) => ['frequency' => PaySchedule::FREQUENCY_MONTHLY, 'first_cutoff_end_day' => null, 'pay_weekday' => null]);
    }

    public function weekly(int $payWeekday = PaySchedule::DEFAULT_PAY_WEEKDAY): static
    {
        return $this->state(fn (array $attributes) => ['frequency' => PaySchedule::FREQUENCY_WEEKLY, 'first_cutoff_end_day' => null, 'pay_weekday' => $payWeekday]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }
}
