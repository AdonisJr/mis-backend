<?php

namespace Database\Factories;

use App\Models\ReviewTemplate;
use App\Models\ReviewTemplateCriterion;
use App\Models\ReviewTemplateSection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewTemplate>
 */
class ReviewTemplateFactory extends Factory
{
    private const NAME_PATTERN = 'Factory review template ###';

    private const SCALE_LABELS = ['Poor', 'Fair', 'Satisfactory', 'Very satisfactory', 'Outstanding'];

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->numerify(self::NAME_PATTERN),
            'applies_to' => null,
            'scale_labels' => self::SCALE_LABELS,
            'has_observations' => false,
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }

    public function withObservations(): static
    {
        return $this->state(fn (array $attributes) => ['has_observations' => true]);
    }

    /** @param list<string> $weights one criterion per weight, in one section */
    public function withWeights(array $weights): static
    {
        return $this->afterCreating(function (ReviewTemplate $template) use ($weights) {
            $section = ReviewTemplateSection::factory()->for($template, 'template')->create(['title' => 'Factory section', 'sort_order' => 1]);

            foreach (array_values($weights) as $position => $weight) {
                ReviewTemplateCriterion::factory()->for($section, 'section')->create([
                    'description' => 'Factory criterion '.($position + 1),
                    'weight' => $weight,
                    'sort_order' => $position + 1,
                ]);
            }
        });
    }
}
