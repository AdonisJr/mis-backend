<?php

namespace Database\Factories;

use App\Models\Holiday;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Holiday>
 */
class HolidayFactory extends Factory
{
    // 2091+ never overlaps the 2030 dates the tests use
    private const FIRST_YEAR = 2091;

    private const MAX_DAY_OFFSET = 3000;

    private const NAME_PATTERN = 'Factory Holiday ###';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'date' => CarbonImmutable::create(self::FIRST_YEAR, 1, 1)->addDays(fake()->unique()->numberBetween(0, self::MAX_DAY_OFFSET))->toDateString(),
            'name' => fake()->numerify(self::NAME_PATTERN),
            'type' => Holiday::TYPE_REGULAR,
        ];
    }

    public function ofType(string $type): static
    {
        return $this->state(fn (array $attributes) => ['type' => $type]);
    }
}
