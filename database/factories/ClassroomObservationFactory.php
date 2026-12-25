<?php

namespace Database\Factories;

use App\Models\PerformanceReview;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClassroomObservation>
 */
class ClassroomObservationFactory extends Factory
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
            'observed_on' => '2090-06-10',
            'observer_name' => 'Factory Observer',
            'class_label' => 'Factory Class',
            'score' => 3,
            'notes' => null,
            'recorded_by_user_id' => User::factory(),
        ];
    }
}
