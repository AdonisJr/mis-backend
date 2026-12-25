<?php

namespace Database\Factories;

use App\Models\ReviewCycle;
use App\Models\SchoolYear;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewCycle>
 */
class ReviewCycleFactory extends Factory
{
    private const NAME_PATTERN = 'Factory cycle ###';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->numerify(self::NAME_PATTERN),
            'school_year_id' => SchoolYear::factory(),
            'period' => 'Factory period',
            'start_date' => '2090-06-01',
            'due_date' => '2090-06-30',
            'status' => ReviewCycle::STATUS_DRAFT,
        ];
    }

    public function open(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ReviewCycle::STATUS_OPEN,
            'opened_at' => '2090-06-01 08:00:00',
        ]);
    }

    public function closed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ReviewCycle::STATUS_CLOSED,
            'opened_at' => '2090-06-01 08:00:00',
            'closed_at' => '2090-07-01 08:00:00',
        ]);
    }
}
