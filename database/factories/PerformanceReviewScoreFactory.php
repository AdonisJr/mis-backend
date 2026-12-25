<?php

namespace Database\Factories;

use App\Models\PerformanceReview;
use App\Models\PerformanceReviewScore;
use App\Models\ReviewTemplateCriterion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PerformanceReviewScore>
 */
class PerformanceReviewScoreFactory extends Factory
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
            'review_template_criterion_id' => ReviewTemplateCriterion::factory(),
            'score' => 3,
            'comment' => null,
        ];
    }
}
