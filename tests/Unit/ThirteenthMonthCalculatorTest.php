<?php

namespace Tests\Unit;

use App\Support\ThirteenthMonthCalculator;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

class ThirteenthMonthCalculatorTest extends TestCase
{
    private const CEILING = '90000.00';

    /** @return array<string, mixed> */
    private function buildItem(string $code, string $kind, string $amount, bool $isFlagged, string $source = 'computed', string $deferred = '0.00'): array
    {
        return ['code' => $code, 'kind' => $kind, 'source' => $source, 'is_thirteenth_month_basic' => $isFlagged, 'amount' => $amount, 'deferred_amount' => $deferred];
    }

    /** @return list<array<string, mixed>> */
    private function buildBasicItems(int $count, string $amount): array
    {
        return array_fill(0, $count, $this->buildItem('BASIC', 'earning', $amount, true));
    }

    /** @return list<array<string, mixed>> the year of example 19 */
    private function buildExample19Items(): array
    {
        return [
            ...$this->buildBasicItems(24, '13050.00'),
            $this->buildItem('ABSENCES', 'attendance', '3600.00', true),
            $this->buildItem('TARDINESS', 'attendance', '225.00', true),
            $this->buildItem('OVERTIME', 'earning', '2000.00', false),
            $this->buildItem('RICE', 'earning', '1500.00', false),
        ];
    }

    private function buildPaidItem(string $code, string $amount): array
    {
        return $this->buildItem($code, 'earning', $amount, false);
    }

    public function test_example_19_absences_and_lates_reduce_the_basic(): void
    {
        $calculator = new ThirteenthMonthCalculator($this->buildExample19Items(), self::CEILING);

        $this->assertSame([
            'basic_pay' => '313200.00',
            'basic_deductions' => '3825.00',
            'thirteenth_month_basic' => '309375.00',
            'entitlement' => '25781.25',
            'paid_to_date' => '0.00',
            'due' => '25781.25',
            'exempt' => '25781.25',
            'taxable' => '0.00',
        ], $calculator->describe(null));
    }

    public function test_unflagged_and_deferred_items_are_left_out(): void
    {
        $calculator = new ThirteenthMonthCalculator([
            ...$this->buildBasicItems(12, '1000.00'),
            $this->buildItem('BASIC', 'earning', '999.00', true, 'deferred'),
            $this->buildItem('BASIC', 'earning', '500.00', false),
            $this->buildItem('ABSENCES', 'attendance', '60.00', true, 'computed', '40.00'),
        ], self::CEILING);

        $this->assertSame('12000.00', (string) $calculator->sumBasicPay());
        $this->assertSame('100.00', (string) $calculator->sumBasicDeductions());
        $this->assertSame('991.67', (string) $calculator->calculateEntitlement());
    }

    public function test_example_20_a_mid_year_hire_gets_a_twelfth_of_the_basic_since_hire(): void
    {
        $calculator = new ThirteenthMonthCalculator($this->buildBasicItems(12, '15000.00'), self::CEILING);

        $this->assertSame('180000.00', (string) $calculator->sumBasicPay()->toScale(2));
        $this->assertSame('15000.00', (string) $calculator->calculateEntitlement());
    }

    public function test_example_21_the_excess_over_the_ceiling_is_taxable(): void
    {
        $calculator = new ThirteenthMonthCalculator($this->buildBasicItems(24, '50000.00'), self::CEILING);
        $split = $calculator->splitExempt($calculator->calculateDue(null));

        $this->assertSame('100000.00', (string) $calculator->calculateEntitlement());
        $this->assertSame(['90000.00', '10000.00'], [(string) $split['exempt']->toScale(2), (string) $split['taxable']->toScale(2)]);
    }

    public function test_a_split_pays_the_percent_then_the_balance(): void
    {
        $firstPart = new ThirteenthMonthCalculator($this->buildExample19Items(), self::CEILING);
        $secondPart = new ThirteenthMonthCalculator([...$this->buildExample19Items(), $this->buildPaidItem('THIRTEENTH_MONTH', '12890.63')], self::CEILING);

        $this->assertSame('12890.63', (string) $firstPart->calculateDue(50));
        $this->assertSame('12890.62', (string) $secondPart->calculateDue(null));
        $this->assertSame('12890.62', (string) $secondPart->calculateDue(99));
    }

    public function test_the_second_part_uses_the_ceiling_room_left(): void
    {
        $firstPart = new ThirteenthMonthCalculator($this->buildBasicItems(24, '50000.00'), self::CEILING);
        $secondPart = new ThirteenthMonthCalculator([...$this->buildBasicItems(24, '50000.00'), $this->buildPaidItem('THIRTEENTH_MONTH', '50000.00')], self::CEILING);
        $firstSplit = $firstPart->splitExempt($firstPart->calculateDue(50));
        $secondSplit = $secondPart->splitExempt($secondPart->calculateDue(null));

        $this->assertSame(['50000.00', '0.00'], [(string) $firstSplit['exempt'], (string) $firstSplit['taxable']]);
        $this->assertSame(['40000.00', '10000.00'], [(string) $secondSplit['exempt'], (string) $secondSplit['taxable']]);
        $this->assertTrue($secondPart->sumExemptPaid()->isEqualTo(BigDecimal::of('50000')));
    }

    public function test_a_negative_base_gives_no_entitlement(): void
    {
        $calculator = new ThirteenthMonthCalculator([
            $this->buildItem('BASIC', 'earning', '1000.00', true),
            $this->buildItem('ABSENCES', 'attendance', '5000.00', true),
        ], self::CEILING);

        $this->assertSame('0.00', (string) $calculator->calculateEntitlement());
        $this->assertSame('0.00', (string) $calculator->calculateDue(null));
    }
}
