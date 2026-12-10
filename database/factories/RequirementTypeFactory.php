<?php

namespace Database\Factories;

use App\Models\RequirementType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RequirementType>
 */
class RequirementTypeFactory extends Factory
{
    // never collide with the seeded codes (PSA, F138, F137, ECCD, GMC, PHOTO) or the fixed test names
    private const NAME_PATTERN = 'Requirement Doc ###';

    private const CODE_PATTERN = 'RQ###';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->numerify(self::NAME_PATTERN),
            'code' => fake()->unique()->numerify(self::CODE_PATTERN),
            'description' => null,
            'applies_to' => RequirementType::APPLIES_TO_ALL,
            'is_required' => true,
            'is_active' => true,
            'display_order' => 0,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }

    public function optional(): static
    {
        return $this->state(fn (array $attributes) => ['is_required' => false]);
    }

    public function forNewStudents(): static
    {
        return $this->state(fn (array $attributes) => ['applies_to' => RequirementType::APPLIES_TO_NEW]);
    }

    public function forTransferees(): static
    {
        return $this->state(fn (array $attributes) => ['applies_to' => RequirementType::APPLIES_TO_TRANSFEREE]);
    }
}
