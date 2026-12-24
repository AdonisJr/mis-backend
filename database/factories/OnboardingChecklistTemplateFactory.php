<?php

namespace Database\Factories;

use App\Models\OnboardingChecklistTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OnboardingChecklistTemplate>
 */
class OnboardingChecklistTemplateFactory extends Factory
{
    private const NAME_PATTERN = 'Factory template ###';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->numerify(self::NAME_PATTERN),
            'is_default' => false,
        ];
    }

    public function asDefault(): static
    {
        return $this->state(fn (array $attributes) => ['is_default' => true]);
    }
}
