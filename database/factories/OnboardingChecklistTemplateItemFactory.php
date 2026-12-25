<?php

namespace Database\Factories;

use App\Models\OnboardingChecklistTemplate;
use App\Models\OnboardingChecklistTemplateItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OnboardingChecklistTemplateItem>
 */
class OnboardingChecklistTemplateItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'template_id' => OnboardingChecklistTemplate::factory(),
            'label' => 'Factory item',
            'kind' => 'task',
            'sort_order' => 1,
        ];
    }
}
