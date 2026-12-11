<?php

namespace Database\Factories;

use App\Models\PhilHealthPremiumRate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PhilHealthPremiumRate>
 */
class PhilHealthPremiumRateFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'rate_percent' => '5.00',
            'income_floor' => '10000.00',
            'income_ceiling' => '100000.00',
        ];
    }
}
