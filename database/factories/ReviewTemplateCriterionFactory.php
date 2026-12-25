<?php

namespace Database\Factories;

use App\Models\ReviewTemplateCriterion;
use App\Models\ReviewTemplateSection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewTemplateCriterion>
 */
class ReviewTemplateCriterionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'review_template_section_id' => ReviewTemplateSection::factory(),
            'description' => 'Factory criterion',
            'weight' => '100.00',
            'sort_order' => 1,
        ];
    }
}
