<?php

namespace Database\Factories;

use App\Models\JobOpening;
use App\Models\Position;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JobOpening>
 */
class JobOpeningFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'position_id' => Position::factory(),
            'slots' => 1,
            'employment_type' => 'regular',
            'description' => 'Factory opening',
            'status' => JobOpening::STATUS_OPEN,
            'opened_on' => '2090-01-02',
        ];
    }

    public function draft(): static
    {
        return $this->state(fn (array $attributes) => ['status' => JobOpening::STATUS_DRAFT, 'opened_on' => null]);
    }

    public function closed(): static
    {
        return $this->state(fn (array $attributes) => ['status' => JobOpening::STATUS_CLOSED, 'closed_on' => '2090-02-01']);
    }

    public function withDemoTeaching(): static
    {
        return $this->state(fn (array $attributes) => ['requires_demo_teaching' => true]);
    }
}
