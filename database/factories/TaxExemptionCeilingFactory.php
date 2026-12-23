<?php

namespace Database\Factories;

use App\Models\TaxExemptionCeiling;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaxExemptionCeiling>
 */
class TaxExemptionCeilingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'key' => TaxExemptionCeiling::KEY_THIRTEENTH_MONTH_AND_OTHER_BENEFITS,
            'amount' => '100000.00',
            'effective_from' => fake()->unique()->dateTimeBetween('2095-01-01', '2150-12-31')->format('Y-m-d'),
        ];
    }
}
