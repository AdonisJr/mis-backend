<?php

namespace Database\Factories;

use App\Models\PayPeriod;
use App\Models\PayrollRun;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayrollRun>
 */
class PayrollRunFactory extends Factory
{
    // never a PR- value, so a factory number cannot take the number the allocator hands out next
    private const NUMBER_PATTERN = 'FPR-######';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => PayrollRun::TYPE_OFF_CYCLE,
            'status' => PayrollRun::STATUS_DRAFT,
            'pay_period_id' => null,
            'pay_date' => '2091-01-15',
            'month_start' => '2091-01-01',
            'prepared_by' => User::factory(),
        ];
    }

    public function regular(PayPeriod $period): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => PayrollRun::TYPE_REGULAR,
            'pay_period_id' => $period->id,
            'pay_date' => $period->pay_date->toDateString(),
            'month_start' => $period->end_date->copy()->startOfMonth()->toDateString(),
        ]);
    }

    public function thirteenthMonth(?int $percent = null): static
    {
        return $this->state(fn (array $attributes) => ['purpose' => PayrollRun::PURPOSE_THIRTEENTH_MONTH, 'thirteenth_month_percent' => $percent]);
    }

    public function annualization(): static
    {
        return $this->state(fn (array $attributes) => ['purpose' => PayrollRun::PURPOSE_ANNUALIZATION]);
    }

    public function finalPay(): static
    {
        return $this->state(fn (array $attributes) => ['purpose' => PayrollRun::PURPOSE_FINAL_PAY]);
    }

    public function computed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => PayrollRun::STATUS_COMPUTED,
            'computed_by' => User::factory(),
            'computed_at' => now(),
        ]);
    }

    public function approved(): static
    {
        return $this->computed()->state(fn (array $attributes) => [
            'status' => PayrollRun::STATUS_APPROVED,
            'run_number' => fake()->unique()->numerify(self::NUMBER_PATTERN),
            'approved_by' => User::factory(),
            'approved_at' => now(),
        ]);
    }

    public function posted(): static
    {
        return $this->approved()->state(fn (array $attributes) => [
            'status' => PayrollRun::STATUS_POSTED,
            'posted_at' => now(),
        ]);
    }

    public function paid(): static
    {
        return $this->posted()->state(fn (array $attributes) => [
            'status' => PayrollRun::STATUS_PAID,
            'paid_at' => now(),
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => PayrollRun::STATUS_CANCELLED,
            'cancelled_by' => User::factory(),
            'cancelled_at' => now(),
            'cancel_reason' => 'Factory cancellation',
        ]);
    }
}
