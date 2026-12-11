<?php

namespace Database\Factories;

use App\Models\WithholdingTaxBracket;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WithholdingTaxBracket>
 */
class WithholdingTaxBracketFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'frequency' => 'monthly',
            'range_from' => '0.00',
            'range_to' => null,
            'base_tax' => '0.00',
            'rate_percent' => '0.00',
            'excess_over' => '0.00',
        ];
    }
}
