<?php

namespace Database\Factories;

use App\Models\PagIbigContributionRate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PagIbigContributionRate>
 */
class PagIbigContributionRateFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'low_salary_ceiling' => '1500.00',
            'ee_low_rate_percent' => '1.00',
            'ee_rate_percent' => '2.00',
            'er_rate_percent' => '2.00',
            'max_fund_salary' => '10000.00',
        ];
    }
}
