<?php

namespace App\Support;

use App\Models\GovernmentClaimLine;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Ages the open lines of submitted claims by days since submission. */
class GovernmentClaimAgingBuilder
{
    public const BUCKETS = ['days_0_30', 'days_31_60', 'days_61_90', 'over_90'];

    public const BUCKET_LIMIT_DAYS = ['days_0_30' => 30, 'days_31_60' => 60, 'days_61_90' => 90];

    private const OVERDUE_BUCKET = 'over_90';

    public function __construct(private readonly string $asOf) {}

    /**
     * @param  Collection<int, Collection<int, GovernmentClaimLine>>  $openLinesByClaim  claim id => its open lines, each with its claim loaded
     * @return array{rows: list<array<string, mixed>>, totals: array<string, string>}
     */
    public function build(Collection $openLinesByClaim): array
    {
        $agingRows = $openLinesByClaim
            ->filter(fn (Collection $openLines) => $openLines->isNotEmpty())
            ->map(fn (Collection $openLines) => $this->buildRow($openLines))
            ->sortBy(fn (array $row) => [$row['submitted_on'], $row['claim_id']])
            ->values();

        return ['rows' => $agingRows->all(), 'totals' => $this->buildTotals($agingRows)];
    }

    /**
     * @param  Collection<int, GovernmentClaimLine>  $openLines
     * @return array<string, mixed>
     */
    private function buildRow(Collection $openLines): array
    {
        $claim = $openLines->first()->claim;
        $submittedOn = $claim->submitted_at->toDateString();
        $bucket = $this->resolveBucket($submittedOn);
        $bucketSums = array_fill_keys(self::BUCKETS, BigDecimal::zero());
        $bucketSums[$bucket] = PaymentAllocation::sumAmounts($openLines->pluck('claimed_amount'));

        return [
            'claim_id' => $claim->id,
            'claim_number' => $claim->claim_number,
            'school_year' => $claim->schoolYear->only(['id', 'name']),
            'program' => $claim->discountType->only(['id', 'name']),
            'submitted_on' => $submittedOn,
            'open_line_count' => $openLines->count(),
            ...array_map(fn (BigDecimal $bucketSum) => AccountBalanceCalculator::formatAmount($bucketSum), $bucketSums),
            'total' => AccountBalanceCalculator::formatAmount($bucketSums[$bucket]),
        ];
    }

    private function resolveBucket(string $submittedOn): string
    {
        $ageDays = (int) Carbon::parse($submittedOn)->diffInDays(Carbon::parse($this->asOf), false);

        foreach (self::BUCKET_LIMIT_DAYS as $bucket => $limitDays) {
            if ($ageDays <= $limitDays) {
                return $bucket;
            }
        }

        return self::OVERDUE_BUCKET;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $agingRows
     * @return array<string, string>
     */
    private function buildTotals(Collection $agingRows): array
    {
        $totals = [];

        foreach ([...self::BUCKETS, 'total'] as $column) {
            $totals[$column] = AccountBalanceCalculator::formatAmount(PaymentAllocation::sumAmounts($agingRows->pluck($column)));
        }

        return $totals;
    }
}
