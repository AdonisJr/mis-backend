<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Employee>
 */
class EmployeeFactory extends Factory
{
    // never an EMP- number, so a factory row cannot collide with an allocated one
    private const NUMBER_PATTERN = 'FEMP-####';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_no' => fake()->unique()->numerify(self::NUMBER_PATTERN),
            'last_name' => fake()->lastName(),
            'first_name' => fake()->firstName(),
            'sex' => 'male',
            'employment_type' => 'regular',
            'employment_status' => Employee::STATUS_ACTIVE,
            'hire_date' => '2020-01-15',
        ];
    }

    public function separated(): static
    {
        return $this->state(fn (array $attributes) => [
            'employment_status' => Employee::STATUS_SEPARATED,
            'separation_date' => '2024-03-31',
            'separation_reason' => 'Factory separation',
        ]);
    }

    public function onLeave(): static
    {
        return $this->state(fn (array $attributes) => ['employment_status' => Employee::STATUS_ON_LEAVE]);
    }

    public function linkedTo(User $user): static
    {
        return $this->state(fn (array $attributes) => ['user_id' => $user->id]);
    }

    // 5 bytes, so it never matches the 4-byte test UID or a 7-byte student UID
    public function withRfid(): static
    {
        return $this->state(fn (array $attributes) => ['rfid' => fake()->unique()->regexify('([0-9A-F]{2}:){4}[0-9A-F]{2}')]);
    }

    public function withSensitiveIds(): static
    {
        return $this->state(fn (array $attributes) => [
            'tin' => '900-000-001',
            'sss_no' => '90-0000001-0',
            'philhealth_no' => '90-000000001-0',
            'pagibig_mid' => '9000-0000-0001',
            'bank_account_no' => '900000000001',
        ]);
    }

    public function withPayProfile(): static
    {
        return $this->state(fn (array $attributes) => [
            'pay_basis' => 'monthly',
            'payment_method' => 'bank',
            'bank_name' => 'Factory Bank',
        ]);
    }
}
