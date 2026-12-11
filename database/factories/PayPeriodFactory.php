<?php

namespace Database\Factories;

use App\Models\PayPeriod;
use App\Models\PaySchedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayPeriod>
 */
class PayPeriodFactory extends Factory
{
    // 2091+ never overlaps the 2027-2028 periods the tests generate
    private const FIRST_YEAR = 2091;

    private const MAX_DAY_OFFSET = 3000;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $periodDate = CarbonImmutable::create(self::FIRST_YEAR, 1, 1)->addDays(fake()->unique()->numberBetween(0, self::MAX_DAY_OFFSET))->toDateString();

        return [
            'pay_schedule_id' => PaySchedule::factory(),
            'start_date' => $periodDate,
            'end_date' => $periodDate,
            'pay_date' => $periodDate,
            'cutoff_index' => 1,
        ];
    }

    public function inPayroll(): static
    {
        return $this->state(fn (array $attributes) => ['status' => PayPeriod::STATUS_IN_PAYROLL]);
    }

    public function paid(): static
    {
        return $this->state(fn (array $attributes) => ['status' => PayPeriod::STATUS_PAID]);
    }
}
