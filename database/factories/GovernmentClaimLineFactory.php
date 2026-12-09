<?php

namespace Database\Factories;

use App\Models\Assessment;
use App\Models\GovernmentClaim;
use App\Models\GovernmentClaimLine;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GovernmentClaimLine>
 */
class GovernmentClaimLineFactory extends Factory
{
    private const REFERENCE_PATTERN = 'FR-####';

    // never equals the 9000 / 7500 amounts the tests assess
    private const DEFAULT_AMOUNT = '1234.00';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'government_claim_id' => GovernmentClaim::factory(),
            'student_id' => Student::factory(),
            'assessment_id' => Assessment::factory(),
            'claimed_amount' => self::DEFAULT_AMOUNT,
            'reference_no' => fake()->numerify(self::REFERENCE_PATTERN),
            'status' => GovernmentClaimLine::STATUS_OPEN,
        ];
    }

    public function paid(): static
    {
        return $this->state(fn (array $attributes) => ['status' => GovernmentClaimLine::STATUS_PAID]);
    }

    public function disallowed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => GovernmentClaimLine::STATUS_DISALLOWED,
            'disallow_reason' => 'Factory disallowance',
            'disallowed_at' => now(),
            'disallowed_by' => User::factory()->accountant(),
        ]);
    }
}
