<?php

namespace Database\Factories;

use App\Models\CashierCloseout;
use App\Models\CashierCloseoutDenomination;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CashierCloseoutDenomination>
 */
class CashierCloseoutDenominationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'cashier_closeout_id' => CashierCloseout::factory(),
            'denomination' => 'bill_1000',
            'quantity' => 1,
        ];
    }
}
