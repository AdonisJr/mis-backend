<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\YearEndClose;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<YearEndClose>
 */
class YearEndCloseFactory extends Factory
{
    // 2000-2009 never collides with the 2029-2031 years the tests use
    private const FIRST_YEAR = 2000;

    private const LAST_YEAR = 2009;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'year' => fake()->unique()->numberBetween(self::FIRST_YEAR, self::LAST_YEAR),
            'status' => YearEndClose::STATUS_PREPARED,
            'prepared_by' => User::factory()->admin(),
            'prepared_at' => now(),
        ];
    }

    public function posted(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => YearEndClose::STATUS_POSTED,
            'posted_by' => User::factory()->admin(),
            'posted_at' => now(),
        ]);
    }

    public function undone(): static
    {
        return $this->posted()->state(fn (array $attributes) => [
            'status' => YearEndClose::STATUS_UNDONE,
            'undone_by' => User::factory()->admin(),
            'undone_at' => now(),
            'undo_reason' => 'Factory undo',
        ]);
    }
}
