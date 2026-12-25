<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\PerformanceReview;
use App\Models\ReviewCycle;
use App\Models\ReviewTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PerformanceReview>
 */
class PerformanceReviewFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'review_cycle_id' => ReviewCycle::factory()->open(),
            'employee_id' => Employee::factory(),
            'review_template_id' => ReviewTemplate::factory(),
            'reviewer_employee_id' => null,
            'status' => PerformanceReview::STATUS_NOT_STARTED,
        ];
    }

    public function inReview(): static
    {
        return $this->state(fn (array $attributes) => ['status' => PerformanceReview::STATUS_IN_REVIEW]);
    }

    public function submitted(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => PerformanceReview::STATUS_SUBMITTED,
            'overall_score' => '3.00',
            'rating_label' => 'Satisfactory',
            'submitted_at' => '2090-06-20 09:00:00',
        ]);
    }

    public function acknowledged(): static
    {
        return $this->submitted()->state(fn (array $attributes) => [
            'status' => PerformanceReview::STATUS_ACKNOWLEDGED,
            'acknowledged_at' => '2090-06-25 09:00:00',
            'acknowledgment_method' => PerformanceReview::METHOD_PAPER,
        ]);
    }
}
