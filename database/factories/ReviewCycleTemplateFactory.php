<?php

namespace Database\Factories;

use App\Models\Position;
use App\Models\ReviewCycle;
use App\Models\ReviewCycleTemplate;
use App\Models\ReviewTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewCycleTemplate>
 */
class ReviewCycleTemplateFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'review_cycle_id' => ReviewCycle::factory(),
            'review_template_id' => ReviewTemplate::factory(),
            'position_id' => Position::factory(),
            'employment_type' => null,
        ];
    }
}
