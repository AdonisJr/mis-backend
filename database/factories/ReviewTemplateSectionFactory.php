<?php

namespace Database\Factories;

use App\Models\ReviewTemplate;
use App\Models\ReviewTemplateSection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewTemplateSection>
 */
class ReviewTemplateSectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'review_template_id' => ReviewTemplate::factory(),
            'title' => 'Factory section',
            'sort_order' => 1,
        ];
    }
}
