<?php

namespace Database\Factories;

use App\Models\PayrollPayslip;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayrollPayslip>
 */
class PayrollPayslipFactory extends Factory
{
    // never PR- / EMP- values, so a factory file name cannot collide with a real payslip
    private const FILE_NAME_PATTERN = 'payslip-FPR-######-FLN-####.pdf';

    private const FILE_PATH_PATTERN = 'hr/payslips/factory/####.pdf';

    private const FILE_SIZE = 2048;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'payroll_run_line_id' => PayrollRunLine::factory()->for(PayrollRun::factory()->posted(), 'run'),
            'snapshot' => [
                'position_title' => null,
                'loan_balances' => [],
                'leave_balances' => [],
                'year_to_date' => ['gross_pay' => '0.00', 'withholding_tax' => '0.00', 'employee_shares' => '0.00'],
            ],
        ];
    }

    public function generated(): static
    {
        return $this->state(fn (array $attributes) => [
            'generated_at' => now(),
            'file_path' => fake()->unique()->numerify(self::FILE_PATH_PATTERN),
            'file_name' => fake()->unique()->numerify(self::FILE_NAME_PATTERN),
            'file_size' => self::FILE_SIZE,
        ]);
    }

    public function queued(): static
    {
        return $this->state(fn (array $attributes) => [
            'delivery_status' => PayrollPayslip::DELIVERY_QUEUED,
            'queued_at' => now(),
            'attempt_count' => 1,
        ]);
    }

    public function sent(): static
    {
        return $this->state(fn (array $attributes) => [
            'delivery_status' => PayrollPayslip::DELIVERY_SENT,
            'queued_at' => now(),
            'sent_at' => now(),
            'attempt_count' => 1,
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (array $attributes) => [
            'delivery_status' => PayrollPayslip::DELIVERY_FAILED,
            'delivery_reason' => PayrollPayslip::SEND_FAILED_MESSAGE,
            'queued_at' => now(),
            'attempt_count' => 1,
        ]);
    }

    public function skipped(): static
    {
        return $this->state(fn (array $attributes) => [
            'delivery_status' => PayrollPayslip::DELIVERY_SKIPPED,
            'delivery_reason' => PayrollPayslip::SKIP_NO_EMAIL_MESSAGE,
        ]);
    }
}
