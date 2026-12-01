<?php

namespace Database\Factories;

use App\Models\PushToken;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PushToken>
 */
class PushTokenFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            // "factory-" tokens never equal the fixed device-a/device-b test tokens
            'token' => fake()->unique()->numerify('ExponentPushToken[factory-#####]'),
            'device_name' => 'Factory Device',
        ];
    }
}
