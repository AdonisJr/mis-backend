<?php

namespace Database\Factories;

use App\Models\Application;
use App\Models\ApplicationStageEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApplicationStageEvent>
 */
class ApplicationStageEventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'application_id' => Application::factory(),
            'user_id' => User::factory(),
            'from_stage' => null,
            'to_stage' => Application::STAGE_APPLIED,
        ];
    }

    public function on(string $dateTime): static
    {
        return $this->state(fn (array $attributes) => ['created_at' => $dateTime, 'updated_at' => $dateTime]);
    }
}
