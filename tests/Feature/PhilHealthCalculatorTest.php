<?php

namespace Tests\Feature;

use App\Support\PhilHealthCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithStatutoryTables;
use Tests\TestCase;

class PhilHealthCalculatorTest extends TestCase
{
    use InteractsWithStatutoryTables;
    use RefreshDatabase;

    private function calculateSalary(string $salary): array
    {
        return PhilHealthCalculator::forPayDate(today())->calculate($salary);
    }

    public function test_salaries_at_or_below_the_floor_use_the_floor(): void
    {
        foreach (['5000.00', '10000.00'] as $salary) {
            $this->assertSame(['basis' => '10000.00', 'premium' => '500.00', 'ee_share' => '250.00', 'er_share' => '250.00'], $this->calculateSalary($salary), $salary);
        }
    }

    public function test_salaries_at_or_above_the_ceiling_use_the_ceiling(): void
    {
        foreach (['100000.00', '150000.00'] as $salary) {
            $this->assertSame(['basis' => '100000.00', 'premium' => '5000.00', 'ee_share' => '2500.00', 'er_share' => '2500.00'], $this->calculateSalary($salary), $salary);
        }
    }

    public function test_a_mid_salary_pays_five_percent_split_in_half(): void
    {
        $this->assertSame(['basis' => '25000.00', 'premium' => '1250.00', 'ee_share' => '625.00', 'er_share' => '625.00'], $this->calculateSalary('25000.00'));
    }

    public function test_an_odd_centavo_goes_to_the_employer_share_and_the_shares_add_up(): void
    {
        $this->assertSame(['basis' => '10000.10', 'premium' => '500.01', 'ee_share' => '250.01', 'er_share' => '250.00'], $this->calculateSalary('10000.10'));
    }
}
