<?php

namespace Database\Factories;

use App\Models\Payee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payee>
 */
class PayeeFactory extends Factory
{
    // never equals the test names (Meralco Inc., Office Depot)
    private const NAME_PATTERN = 'Factory Payee ####';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->numerify(self::NAME_PATTERN),
            'tin' => null,
            'address' => null,
            'contact_no' => null,
            'email' => null,
            'default_expense_account_id' => null,
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }
}
