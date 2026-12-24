<?php

namespace Database\Factories;

use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    // 08-prefixed so a factory contact never equals a fixed 09-prefixed test contact
    private const CONTACT_PATTERN = '08#########';

    // 0999-prefixed so a factory number never equals a fixed 0917-prefixed test number
    private const PARENT_MOBILE_PATTERN = '0999#######';

    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    public function admin(): static
    {
        return $this->afterCreating(function (User $user) {
            $user->roles()->attach(Role::firstOrCreate(['name' => Role::ADMIN]));
        });
    }

    public function registrar(): static
    {
        return $this->afterCreating(function (User $user) {
            $user->roles()->attach(Role::firstOrCreate(['name' => Role::REGISTRAR]));
        });
    }

    public function cashier(): static
    {
        return $this->afterCreating(function (User $user) {
            $user->roles()->attach(Role::firstOrCreate(['name' => Role::CASHIER]));
        });
    }

    public function teacher(): static
    {
        return $this->afterCreating(function (User $user) {
            $user->roles()->attach(Role::firstOrCreate(['name' => Role::TEACHER]));
        });
    }

    public function accountant(): static
    {
        return $this->afterCreating(function (User $user) {
            $user->roles()->attach(Role::firstOrCreate(['name' => Role::ACCOUNTANT]));
        });
    }

    public function hr(): static
    {
        return $this->afterCreating(function (User $user) {
            $user->roles()->attach(Role::firstOrCreate(['name' => Role::HR]));
        });
    }

    public function employee(): static
    {
        return $this->afterCreating(function (User $user) {
            $user->roles()->attach(Role::firstOrCreate(['name' => Role::EMPLOYEE]));
        });
    }

    public function studentAccount(?Student $student = null): static
    {
        return $this->state(fn (array $attributes) => ['email' => null])->afterCreating(function (User $user) use ($student) {
            $user->roles()->attach(Role::firstOrCreate(['name' => Role::STUDENT]));
            ($student ?? Student::factory()->create())->forceFill(['user_id' => $user->id])->save();
        });
    }

    public function parentAccount(): static
    {
        return $this->state(fn (array $attributes) => [
            'email' => null,
            'mobile_number' => fake()->unique()->numerify(self::PARENT_MOBILE_PATTERN),
        ])->afterCreating(function (User $user) {
            $user->roles()->attach(Role::firstOrCreate(['name' => Role::PARENT]));
        });
    }

    public function mustChangePassword(): static
    {
        return $this->state(fn (array $attributes) => ['must_change_password' => true]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }

    public function withContact(): static
    {
        return $this->state(fn (array $attributes) => ['contact' => fake()->numerify(self::CONTACT_PATTERN)]);
    }
}
