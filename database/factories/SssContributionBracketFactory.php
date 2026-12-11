<?php

namespace Database\Factories;

use App\Models\SssContributionBracket;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SssContributionBracket>
 */
class SssContributionBracketFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'range_from' => '0.00',
            'range_to' => null,
            'msc' => '5000.00',
            'ee_share' => '250.00',
            'er_share' => '500.00',
            'ec' => '10.00',
            'mpf_ee' => '0.00',
            'mpf_er' => '0.00',
        ];
    }
}
