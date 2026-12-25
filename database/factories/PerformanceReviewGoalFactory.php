<?php

namespace Database\Factories;

use App\Models\PerformanceReview;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PerformanceReviewGoal>
 */
class PerformanceReviewGoalFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'performance_review_id' => PerformanceReview::factory(),
            'body' => 'Factory goal',
            'sort_order' => 1,
        ];
    }
}
