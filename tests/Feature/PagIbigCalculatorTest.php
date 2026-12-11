<?php

namespace Tests\Feature;

use App\Support\PagIbigCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithStatutoryTables;
use Tests\TestCase;

class PagIbigCalculatorTest extends TestCase
{
    use InteractsWithStatutoryTables;
    use RefreshDatabase;

    private function calculateSalary(string $salary): array
    {
        return PagIbigCalculator::forPayDate(today())->calculate($salary);
    }

    public function test_the_low_rate_applies_up_to_and_including_the_ceiling(): void
    {
        $this->assertSame(['basis' => '1500.00', 'ee_share' => '15.00', 'er_share' => '30.00'], $this->calculateSalary('1500.00'));
        $this->assertSame(['basis' => '1500.01', 'ee_share' => '30.00', 'er_share' => '30.00'], $this->calculateSalary('1500.01'));
        $this->assertSame(['basis' => '1000.00', 'ee_share' => '10.00', 'er_share' => '20.00'], $this->calculateSalary('1000.00'));
    }

    public function test_the_basis_is_capped_at_the_maximum_fund_salary(): void
    {
        foreach (['10000.00', '25000.00'] as $salary) {
            $this->assertSame(['basis' => '10000.00', 'ee_share' => '200.00', 'er_share' => '200.00'], $this->calculateSalary($salary), $salary);
        }
    }

    public function test_shares_are_rounded_half_up(): void
    {
        $this->assertSame(['basis' => '1234.56', 'ee_share' => '12.35', 'er_share' => '24.69'], $this->calculateSalary('1234.56'));
    }
}
