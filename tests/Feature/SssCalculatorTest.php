<?php

namespace Tests\Feature;

use App\Models\SssContributionBracket;
use App\Support\SssCalculator;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithStatutoryTables;
use Tests\TestCase;

class SssCalculatorTest extends TestCase
{
    use InteractsWithStatutoryTables;
    use RefreshDatabase;

    private function calculateSalary(string $salary): array
    {
        return SssCalculator::forPayDate(today())->calculate($salary);
    }

    public function test_every_seeded_bracket_is_found_by_its_edges(): void
    {
        $brackets = $this->findSeededVersion('sss')->listRows()->values();

        foreach ($brackets as $bracketIndex => $bracket) {
            $this->assertSame($bracket->msc, $this->calculateSalary($bracket->range_from)['msc'], 'from '.$bracket->range_from);

            if ($bracket->range_to === null) {
                continue;
            }

            $nextBracket = $brackets[$bracketIndex + 1];
            $this->assertSame($bracket->msc, $this->calculateSalary($bracket->range_to)['msc'], 'to '.$bracket->range_to);
            $this->assertSame($nextBracket->msc, $this->calculateSalary((string) BigDecimal::of($bracket->range_to)->plus('0.01'))['msc']);
        }
    }

    public function test_floor_anchor_gives_the_minimum_msc(): void
    {
        $firstBracket = $this->findSeededVersion('sss')->listRows()->first();

        foreach (['1.00', $firstBracket->range_to] as $salary) {
            $contribution = $this->calculateSalary($salary);

            $this->assertSame('5000.00', $contribution['msc']);
            $this->assertSame('250.00', $contribution['ee_share']);
            $this->assertSame('500.00', $contribution['er_share']);
        }
    }

    public function test_ceiling_anchor_gives_the_maximum_msc_with_the_mpf_split(): void
    {
        $lastBracket = $this->findSeededVersion('sss')->listRows()->last();

        $contribution = $this->calculateSalary('1000000.00');

        $this->assertSame('35000.00', $contribution['msc']);
        $this->assertSame('1000.00', $contribution['ee_share']);
        $this->assertSame('750.00', $contribution['mpf_ee']);
        $this->assertSame('2000.00', $contribution['er_share']);
        $this->assertSame('1500.00', $contribution['mpf_er']);
        $this->assertSame('1750.00', $contribution['ee_total']);
        $this->assertSame((string) BigDecimal::of('3500.00')->plus($lastBracket->ec)->toScale(2), $contribution['er_total']);
    }

    public function test_the_mpf_starts_above_an_msc_of_20000(): void
    {
        $brackets = $this->findSeededVersion('sss')->listRows();
        $atLimit = $brackets->firstWhere('msc', '20000.00');
        $aboveLimit = $brackets->firstWhere('msc', '20500.00');

        $limitContribution = $this->calculateSalary($atLimit->range_from);
        $aboveContribution = $this->calculateSalary($aboveLimit->range_from);

        $this->assertSame(['0.00', '0.00'], [$limitContribution['mpf_ee'], $limitContribution['mpf_er']]);
        $this->assertSame(['25.00', '50.00'], [$aboveContribution['mpf_ee'], $aboveContribution['mpf_er']]);
    }

    public function test_input_is_rounded_half_up_before_lookup(): void
    {
        $brackets = $this->findSeededVersion('sss')->listRows()->values();
        /** @var SssContributionBracket $secondBracket */
        $secondBracket = $brackets[1];
        $secondStart = BigDecimal::of($secondBracket->range_from);

        $this->assertSame($secondBracket->msc, $this->calculateSalary((string) $secondStart->minus('0.005'))['msc']);
        $this->assertSame($brackets[0]->msc, $this->calculateSalary((string) $secondStart->minus('0.006'))['msc']);
    }
}
