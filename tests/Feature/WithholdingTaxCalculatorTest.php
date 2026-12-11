<?php

namespace Tests\Feature;

use App\Support\WithholdingTaxCalculator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Feature\Concerns\InteractsWithStatutoryTables;
use Tests\TestCase;

class WithholdingTaxCalculatorTest extends TestCase
{
    use InteractsWithStatutoryTables;
    use RefreshDatabase;

    private function calculateTax(string $amount, string $frequency): string
    {
        return WithholdingTaxCalculator::forPayDate(today())->calculateTax($amount, $frequency);
    }

    private function assertKeyedTaxes(string $frequency): void
    {
        $brackets = $this->findSeededVersion('bir_withholding')->listRows()->where('frequency', $frequency)->values();
        $previousEndTax = null;

        foreach ($brackets as $bracket) {
            $startTax = $this->calculateTax($bracket->range_from, $frequency);
            $this->assertSame($this->computeExpectedTax($bracket->range_from, $bracket), $startTax, $frequency.' from '.$bracket->range_from);
            $this->assertTrue($previousEndTax === null || BigDecimal::of($previousEndTax)->isLessThanOrEqualTo($startTax), $frequency.' ordering at '.$bracket->range_from);
            $previousEndTax = $bracket->range_to === null ? null : $this->calculateTax($bracket->range_to, $frequency);

            if ($bracket->range_to !== null) {
                $this->assertSame($this->computeExpectedTax($bracket->range_to, $bracket), $previousEndTax, $frequency.' to '.$bracket->range_to);
            }
        }
    }

    private function computeExpectedTax(string $amount, object $bracket): string
    {
        $excessTax = BigDecimal::of($amount)->minus($bracket->excess_over)->multipliedBy($bracket->rate_percent)->dividedBy(100, 2, RoundingMode::HalfUp);

        return (string) $excessTax->plus($bracket->base_tax)->toScale(2);
    }

    public function test_daily_brackets_are_keyed_to_the_seeded_rows(): void
    {
        $this->assertKeyedTaxes('daily');
    }

    public function test_weekly_brackets_are_keyed_to_the_seeded_rows(): void
    {
        $this->assertKeyedTaxes('weekly');
    }

    public function test_semi_monthly_brackets_are_keyed_to_the_seeded_rows(): void
    {
        $this->assertKeyedTaxes('semi_monthly');
    }

    public function test_monthly_brackets_are_keyed_to_the_seeded_rows(): void
    {
        $this->assertKeyedTaxes('monthly');
    }

    public function test_annual_brackets_are_keyed_to_the_seeded_rows(): void
    {
        $this->assertKeyedTaxes('annual');
    }

    public function test_the_verified_monthly_anchors(): void
    {
        $this->assertSame('0.00', $this->calculateTax('20833.00', 'monthly'));
        $this->assertSame('625.05', $this->calculateTax('25000.00', 'monthly'));
    }

    public function test_a_zero_or_negative_amount_pays_no_tax(): void
    {
        $this->assertSame('0.00', $this->calculateTax('0.00', 'monthly'));
        $this->assertSame('0.00', $this->calculateTax('-5.00', 'monthly'));
    }

    public function test_an_unknown_frequency_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown pay frequency: hourly');

        $this->calculateTax('25000.00', 'hourly');
    }

    public function test_the_tax_is_rounded_half_up(): void
    {
        $this->assertSame('0.01', $this->calculateTax('20833.04', 'monthly'));
        $this->assertSame('0.00', $this->calculateTax('20833.03', 'monthly'));
    }
}
