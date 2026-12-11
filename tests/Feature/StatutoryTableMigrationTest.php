<?php

namespace Tests\Feature;

use App\Models\ContributionTiming;
use App\Models\PagIbigContributionRate;
use App\Models\PhilHealthPremiumRate;
use App\Models\SssContributionBracket;
use App\Models\StatutoryTableVersion;
use App\Models\WithholdingTaxBracket;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\InteractsWithStatutoryTables;
use Tests\TestCase;

class StatutoryTableMigrationTest extends TestCase
{
    use InteractsWithStatutoryTables;
    use RefreshDatabase;

    private const SEED_MIGRATIONS = [
        'sss' => '2026_12_15_100006_seed_sss_contribution_table.php',
        'philhealth' => '2026_12_15_100007_seed_philhealth_premium_table.php',
        'pagibig' => '2026_12_15_100008_seed_pagibig_contribution_table.php',
        'bir_withholding' => '2026_12_15_100009_seed_withholding_tax_table.php',
    ];

    private const CIRCULARS = [
        'sss' => 'SSS Circular No. 2024-006',
        'philhealth' => 'PhilHealth Circular No. 2020-0005; PhilHealth Advisory No. PA2025-0002',
        'pagibig' => 'HDMF Circular No. 460',
        'bir_withholding' => 'BIR Revenue Regulations No. 11-2018, Annex E (effective 2023-01-01)',
    ];

    private const TIMINGS_MIGRATION = '2026_12_15_100010_seed_contribution_timings.php';

    private function runMigration(string $fileName, string $direction): void
    {
        $migration = require database_path('migrations/'.$fileName);
        $migration->{$direction}();
    }

    private function assertContiguousBrackets(iterable $brackets): void
    {
        $previousBracket = null;

        foreach ($brackets as $bracket) {
            $expectedStart = $previousBracket === null ? BigDecimal::of('0.00') : BigDecimal::of($previousBracket->range_to)->plus('0.01');
            $this->assertTrue(BigDecimal::of($bracket->range_from)->isEqualTo($expectedStart), $bracket->range_from);
            $this->assertTrue($previousBracket === null || $previousBracket->range_to !== null);
            $previousBracket = $bracket;
        }

        $this->assertNull($previousBracket->range_to);
    }

    public function test_each_agency_has_one_active_version_in_force_today_with_its_circular(): void
    {
        foreach (self::CIRCULARS as $agency => $circular) {
            $versionInForce = StatutoryTableVersion::findInForce($agency, today());

            $this->assertNotNull($versionInForce, $agency);
            $this->assertSame($circular, $versionInForce->source_circular);
            $this->assertNull($versionInForce->effective_to);
            $this->assertSame(1, StatutoryTableVersion::where('agency', $agency)->count());
        }
    }

    public function test_sss_table_has_61_contiguous_rows(): void
    {
        $brackets = $this->findSeededVersion('sss')->listRows();

        $this->assertCount(61, $brackets);
        $this->assertContiguousBrackets($brackets);
        $this->assertSame('5000.00', $brackets->first()->msc);
        $this->assertSame('0.00', $brackets->first()->range_from);
        $this->assertSame('35000.00', $brackets->last()->msc);
        $this->assertNull($brackets->last()->range_to);
    }

    public function test_philhealth_and_pagibig_tables_carry_their_verified_values(): void
    {
        $philHealthRate = PhilHealthPremiumRate::sole();
        $pagIbigRate = PagIbigContributionRate::sole();

        $this->assertSame(['5.00', '10000.00', '100000.00'], [$philHealthRate->rate_percent, $philHealthRate->income_floor, $philHealthRate->income_ceiling]);
        $this->assertSame(
            ['1500.00', '1.00', '2.00', '2.00', '10000.00'],
            [$pagIbigRate->low_salary_ceiling, $pagIbigRate->ee_low_rate_percent, $pagIbigRate->ee_rate_percent, $pagIbigRate->er_rate_percent, $pagIbigRate->max_fund_salary],
        );
    }

    public function test_withholding_table_has_6_contiguous_rows_per_frequency(): void
    {
        $brackets = $this->findSeededVersion('bir_withholding')->listRows();

        $this->assertCount(30, $brackets);

        foreach (WithholdingTaxBracket::FREQUENCIES as $frequency) {
            $frequencyBrackets = $brackets->where('frequency', $frequency)->values();
            $this->assertCount(6, $frequencyBrackets, $frequency);
            $this->assertContiguousBrackets($frequencyBrackets);
        }

        $monthlyRowTwo = $brackets->where('frequency', 'monthly')->values()[1];
        $this->assertSame(['20833.01', '33332.99', '0.00', '15.00', '20833.00'], [$monthlyRowTwo->range_from, $monthlyRowTwo->range_to, $monthlyRowTwo->base_tax, $monthlyRowTwo->rate_percent, $monthlyRowTwo->excess_over]);
    }

    public function test_contribution_timings_are_seeded_as_second(): void
    {
        $timings = ContributionTiming::orderBy('id')->get();

        $this->assertSame(ContributionTiming::CONTRIBUTIONS, $timings->pluck('contribution')->all());
        $this->assertSame(['second', 'second', 'second'], $timings->pluck('timing')->all());
    }

    public function test_rerunning_every_seed_adds_nothing(): void
    {
        $versionCount = StatutoryTableVersion::count();
        $rowCount = SssContributionBracket::count() + WithholdingTaxBracket::count();

        foreach (self::SEED_MIGRATIONS as $fileName) {
            $this->runMigration($fileName, 'up');
        }

        $this->runMigration(self::TIMINGS_MIGRATION, 'up');

        $this->assertSame($versionCount, StatutoryTableVersion::count());
        $this->assertSame($rowCount, SssContributionBracket::count() + WithholdingTaxBracket::count());
        $this->assertSame(3, ContributionTiming::count());
    }

    public function test_down_removes_the_sole_seeded_version_and_keeps_it_when_another_version_exists(): void
    {
        $this->runMigration(self::SEED_MIGRATIONS['sss'], 'down');

        $this->assertSame(0, StatutoryTableVersion::where('agency', 'sss')->count());
        $this->assertSame(0, SssContributionBracket::count());

        $this->runMigration(self::SEED_MIGRATIONS['sss'], 'up');
        StatutoryTableVersion::factory()->withRows()->create();
        $this->runMigration(self::SEED_MIGRATIONS['sss'], 'down');

        $this->assertSame(2, StatutoryTableVersion::where('agency', 'sss')->count());
        $this->assertSame(62, SssContributionBracket::count());
    }

    public function test_seeded_versions_are_active_with_an_activation_time(): void
    {
        $activeCount = StatutoryTableVersion::active()->whereNotNull('activated_at')->count();

        $this->assertSame(4, $activeCount);
        $this->assertSame(4, DB::table('statutory_table_versions')->where('status', 'active')->count());
    }
}
