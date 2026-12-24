<?php

namespace Database\Factories;

use App\Models\HrDocumentType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HrDocumentType>
 */
class HrDocumentTypeFactory extends Factory
{
    // never collide with the 12 seeded names or the fixed test names
    private const NAME_PATTERN = 'Factory HR Doc ###';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->numerify(self::NAME_PATTERN),
            'description' => null,
            'is_active' => true,
        ];
    }

    public function employeeVisible(): static
    {
        return $this->state(fn (array $attributes) => ['is_employee_visible' => true]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }
}
