<?php

namespace Database\Factories;

use App\Models\Applicant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Applicant>
 */
class ApplicantFactory extends Factory
{
    // never the fixed test names or emails
    private const LAST_NAME_PATTERN = 'Factorylast###';

    private const EMAIL_PATTERN = 'applicant###@factory.test';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'last_name' => fake()->unique()->numerify(self::LAST_NAME_PATTERN),
            'first_name' => 'Factoryfirst',
            'email' => fake()->unique()->numerify(self::EMAIL_PATTERN),
            'birth_date' => null,
            'source' => 'walk_in',
        ];
    }

    public function purged(): static
    {
        return $this->state(fn (array $attributes) => [
            ...array_fill_keys(Applicant::PERSONAL_FIELDS, null),
            'purged_at' => '2090-06-01 00:00:00',
        ]);
    }

    public function bornOn(string $date): static
    {
        return $this->state(fn (array $attributes) => ['birth_date' => $date]);
    }
}
