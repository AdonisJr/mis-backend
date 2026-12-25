<?php

namespace Database\Factories;

use App\Models\Applicant;
use App\Models\Application;
use App\Models\JobOpening;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Application>
 */
class ApplicationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'applicant_id' => Applicant::factory(),
            'job_opening_id' => JobOpening::factory(),
            'stage' => Application::STAGE_APPLIED,
        ];
    }

    public function atStage(string $stage): static
    {
        return $this->state(fn (array $attributes) => ['stage' => $stage]);
    }
}
