<?php

namespace Tests\Feature;

use App\Models\DiscountType;
use App\Models\PostingMapping;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithGovernmentClaims;
use Tests\TestCase;

class GovernmentReceivablesReportTest extends TestCase
{
    use InteractsWithGovernmentClaims;
    use RefreshDatabase;

    private const MONEY_COLUMNS = [
        'assessed_total', 'claimed_total', 'collected_total', 'disallowed_total', 'unclaimed_total', 'open_total', 'claim_difference_total', 'outstanding_total',
    ];

    private const AGING_ROW_KEYS = [
        'claim_id', 'claim_number', 'school_year', 'program', 'submitted_on', 'open_line_count', 'days_0_30', 'days_31_60', 'days_61_90', 'over_90', 'total',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpGovernmentFixtures();
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function provideAgingEdges(): array
    {
        return [
            'day 30' => [30, 'days_0_30'],
            'day 31' => [31, 'days_31_60'],
            'day 60' => [60, 'days_31_60'],
            'day 61' => [61, 'days_61_90'],
            'day 90' => [90, 'days_61_90'],
            'day 91' => [91, 'over_90'],
        ];
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function provideBadQueries(): array
    {
        return ['bad as_of' => [['as_of' => '2030-13-01'], 'as_of'], 'bad school year' => [['school_year_id' => 'abc'], 'school_year_id']];
    }

    /**
     * @param  array<string, string>  $expected
     * @param  array<string, mixed>  $row
     */
    private function assertMoney(array $expected, array $row): void
    {
        $actual = array_intersect_key($row, $expected);
        ksort($actual);
        ksort($expected);
        $this->assertSame($expected, $actual);
    }

    public function test_report_totals_per_year_and_program(): void
    {
        $paid = $this->assessGrantee($this->escType);
        $disallowed = $this->assessGrantee($this->escType);
        $open = $this->assessGrantee($this->escType);
        $this->assessGrantee($this->escType);
        $claim = $this->submitClaim($this->createClaim([$paid->id, $disallowed->id, $open->id])['id']);
        $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => [$claim['lines'][0]['id']]])->assertCreated();
        $this->disallowLine($claim['lines'][1]['id'])->assertOk();

        $response = $this->fetchReport()->assertOk();

        $report = $response->json('government_receivables');
        $this->assertSame(['as_of', 'rows', 'totals', 'aging', 'tie_out'], array_keys($report));
        $this->assertSame(self::CLAIM_DATE, $report['as_of']);
        $this->assertCount(1, $report['rows']);
        $this->assertSame(self::REPORT_ROW_KEYS, array_keys($report['rows'][0]));
        $this->assertSame(self::MONEY_COLUMNS, array_keys($report['totals']));
        $expected = [
            'assessed_total' => '36000.00', 'claimed_total' => '27000.00', 'collected_total' => '9000.00', 'disallowed_total' => '9000.00', 'unclaimed_total' => '9000.00',
            'open_total' => '9000.00', 'claim_difference_total' => '0.00', 'outstanding_total' => '18000.00',
        ];
        $this->assertMoney($expected, $report['rows'][0]);
        $this->assertSame($expected, $report['totals']);
        $this->assertSame(['id' => $this->escType->id, 'name' => 'ESC Grant'], $report['rows'][0]['program']);
        $this->assertSame(['id' => $this->schoolYear->id, 'name' => '2030-2031'], $report['rows'][0]['school_year']);
        $this->assertSame(['18000.00', '18000.00', '0.00', true], [$report['tie_out']['subledger_total'], $report['tie_out']['gl_balance'], $report['tie_out']['difference'], $report['tie_out']['is_mapped']]);
    }

    public function test_report_shows_the_claim_difference_and_ties_out(): void
    {
        $student = $this->assessGrantee($this->escType);
        $claim = $this->submitClaim($this->createClaim([$student->id])['id']);
        $this->escType->forceFill(['value' => self::REVISED_VALUE])->save();
        $this->postReassess($claim['lines'][0]['assessment_id'], $this->cashPlan)->assertCreated();

        $report = $this->fetchReport()->assertOk()->json('government_receivables');

        $this->assertMoney([
            'assessed_total' => '7500.00', 'claimed_total' => '9000.00', 'unclaimed_total' => '0.00', 'open_total' => '9000.00', 'claim_difference_total' => '-1500.00', 'outstanding_total' => '7500.00',
        ], $report['totals']);
        $this->assertSame(['7500.00', '7500.00', '0.00'], [$report['tie_out']['subledger_total'], $report['tie_out']['gl_balance'], $report['tie_out']['difference']]);
    }

    #[DataProvider('provideAgingEdges')]
    public function test_aging_bucket_edges(int $ageDays, string $expectedBucket): void
    {
        $claim = $this->createSubmittedClaim(1);
        $asOf = CarbonImmutable::parse(self::CLAIM_DATE)->addDays($ageDays)->toDateString();

        $aging = $this->fetchReport(['as_of' => $asOf])->assertOk()->json('government_receivables.aging');

        $this->assertCount(1, $aging['rows']);
        $this->assertSame(self::AGING_ROW_KEYS, array_keys($aging['rows'][0]));
        $this->assertSame([$claim['id'], 'GC-000001', self::CLAIM_DATE, 1, '9000.00'], [$aging['rows'][0]['claim_id'], $aging['rows'][0]['claim_number'], $aging['rows'][0]['submitted_on'], $aging['rows'][0]['open_line_count'], $aging['rows'][0]['total']]);
        foreach (['days_0_30', 'days_31_60', 'days_61_90', 'over_90'] as $bucket) {
            $this->assertSame($bucket === $expectedBucket ? '9000.00' : '0.00', $aging['rows'][0][$bucket]);
            $this->assertSame($bucket === $expectedBucket ? '9000.00' : '0.00', $aging['totals'][$bucket]);
        }
        $this->assertSame('9000.00', $aging['totals']['total']);
    }

    public function test_as_of_excludes_later_collections_and_counts_a_later_void_as_valid(): void
    {
        $claim = $this->createSubmittedClaim(1);
        $this->travelTo(CarbonImmutable::parse('2030-07-16 10:00:00', self::MANILA));
        $collectionId = $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => [$claim['lines'][0]['id']], 'collection_date' => '2030-07-16'])->assertCreated()->json('government_claim.collections.0.id');
        $this->travelTo(CarbonImmutable::parse('2030-07-20 10:00:00', self::MANILA));
        $this->voidCollection($collectionId)->assertOk();

        $this->assertMoney(['collected_total' => '0.00', 'open_total' => '9000.00'], $this->fetchReport(['as_of' => '2030-07-15'])->json('government_receivables.totals'));
        $this->assertMoney(['collected_total' => '9000.00', 'open_total' => '0.00', 'claimed_total' => '9000.00'], $this->fetchReport(['as_of' => '2030-07-18'])->json('government_receivables.totals'));
        $afterVoid = $this->fetchReport(['as_of' => '2030-07-20'])->json('government_receivables');
        $this->assertMoney(['collected_total' => '0.00', 'open_total' => '9000.00'], $afterVoid['totals']);
        $this->assertSame(['9000.00', '9000.00', '0.00'], [$afterVoid['tie_out']['subledger_total'], $afterVoid['tie_out']['gl_balance'], $afterVoid['tie_out']['difference']]);
        $this->assertSame([], $this->fetchReport(['as_of' => '2030-07-14'])->json('government_receivables.rows'));
    }

    public function test_unmapped_receivable_has_no_gl_balance(): void
    {
        $this->createSubmittedClaim(1);
        $this->unmapPurpose(PostingMapping::PURPOSE_RECEIVABLE_GOVERNMENT);

        $tieOut = $this->fetchReport()->assertOk()->json('government_receivables.tie_out');

        $this->assertSame(['subledger_total' => '9000.00', 'gl_balance' => null, 'difference' => null, 'is_mapped' => false], $tieOut);
    }

    public function test_filters_narrow_rows_and_aging_but_not_the_tie_out(): void
    {
        $voucherType = DiscountType::factory()->government()->create(['name' => 'SHS Voucher', 'value' => '5000.00', 'stages' => $this->escType->stages]);
        $this->createSubmittedClaim(1);
        $voucherClaim = $this->submitClaim($this->postClaim([$this->assessGrantee($voucherType)->id], ['discount_type_id' => $voucherType->id])->assertCreated()->json('government_claim.id'));

        $all = $this->fetchReport()->assertOk()->json('government_receivables');
        $filtered = $this->fetchReport(['discount_type_id' => $voucherType->id, 'school_year_id' => $this->schoolYear->id])->assertOk()->json('government_receivables');

        $this->assertCount(2, $all['rows']);
        $this->assertSame(['ESC Grant', 'SHS Voucher'], array_column(array_column($all['rows'], 'program'), 'name'));
        $this->assertCount(2, $all['aging']['rows']);
        $this->assertSame(['SHS Voucher'], array_column(array_column($filtered['rows'], 'program'), 'name'));
        $this->assertSame([$voucherClaim['id']], array_column($filtered['aging']['rows'], 'claim_id'));
        $this->assertSame('5000.00', $filtered['totals']['outstanding_total']);
        $this->assertSame('14000.00', $filtered['tie_out']['subledger_total']);
        $this->assertSame($all['tie_out'], $filtered['tie_out']);
    }

    #[DataProvider('provideBadQueries')]
    public function test_report_rejects_bad_input(array $query, string $errorKey): void
    {
        $this->fetchReport($query)->assertUnprocessable()->assertJsonValidationErrors([$errorKey]);
    }
}
