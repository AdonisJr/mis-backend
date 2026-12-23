<?php

namespace Tests\Feature;

use App\Models\PayrollCarriedDay;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollRunMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_run_number_is_unique(): void
    {
        PayrollRun::factory()->approved()->create(['run_number' => 'PR-000777']);

        $this->expectException(UniqueConstraintViolationException::class);

        PayrollRun::factory()->approved()->create(['run_number' => 'PR-000777']);
    }

    public function test_an_employee_has_one_line_per_run(): void
    {
        $line = PayrollRunLine::factory()->create();

        $this->expectException(UniqueConstraintViolationException::class);

        PayrollRunLine::factory()->create(['payroll_run_id' => $line->payroll_run_id, 'employee_id' => $line->employee_id]);
    }

    public function test_a_date_is_carried_once_per_employee(): void
    {
        $line = PayrollRunLine::factory()->create();
        $attributes = ['employee_id' => $line->employee_id, 'date' => '2030-09-13', 'source_line_id' => $line->id, 'pay_basis' => 'monthly', 'daily_rate' => '1000.0000', 'hourly_rate' => '125.0000', 'assumed_amount' => '100.00'];
        PayrollCarriedDay::create($attributes);

        $this->expectException(UniqueConstraintViolationException::class);

        PayrollCarriedDay::create($attributes);
    }
}
