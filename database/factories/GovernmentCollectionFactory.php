<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\GovernmentClaim;
use App\Models\GovernmentCollection;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GovernmentCollection>
 */
class GovernmentCollectionFactory extends Factory
{
    private const REFERENCE_PATTERN = 'FL-####';

    private const DEFAULT_AMOUNT = '1234.00';

    private const COLLECTION_DATE = '2019-06-15';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'government_claim_id' => GovernmentClaim::factory()->submitted(),
            'collection_date' => self::COLLECTION_DATE,
            'amount' => self::DEFAULT_AMOUNT,
            'reference_no' => fake()->numerify(self::REFERENCE_PATTERN),
            'bank_account_id' => Account::factory(),
            'recorded_by' => User::factory()->accountant(),
        ];
    }

    public function voided(): static
    {
        return $this->state(fn (array $attributes) => [
            'voided_at' => now(),
            'voided_by' => User::factory()->accountant(),
            'void_reason' => 'Factory void',
        ]);
    }
}
