<?php

namespace App\Support;

use App\Models\Assessment;
use App\Models\DiscountType;
use App\Models\GovernmentClaim;
use App\Models\GovernmentClaimLine;
use App\Models\GovernmentCollection;
use App\Models\PostingMapping;
use App\Models\SchoolYear;
use App\Models\StudentDiscount;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Government receivables as of a date, per school year and government type, with aging and the general ledger tie-out. */
class GovernmentReceivablesBuilder
{
    private const NO_PROGRAM_KEY = 'none';

    private const SUM_COLUMNS = ['assessed', 'claimed', 'collected', 'disallowed', 'unclaimed', 'open', 'claim_difference'];

    /** @var array<string, array<string, mixed>> row key => school year id, type id and one BigDecimal per sum column */
    private array $rowSums = [];

    /** @var list<int>|null */
    private ?array $paidLineIds = null;

    public function __construct(private readonly string $asOf) {}

    /** @return array<string, mixed> */
    public function build(?int $schoolYearId, ?int $discountTypeId): array
    {
        $assessedByStudent = $this->loadAssessedAmounts();
        $claimedLines = $this->loadClaimedLines();
        $this->rowSums = [];

        $this->sumAssessed($assessedByStudent, $this->buildClaimedKeys($claimedLines));
        $this->sumLines($claimedLines, $assessedByStudent);
        $this->sumCollections();

        $allRows = $this->buildRows();
        $listedRows = $allRows->filter(fn (array $row) => $this->isListed($row, $schoolYearId, $discountTypeId))->values();
        $openLinesByClaim = $this->listOpenLines($claimedLines)
            ->filter(fn (GovernmentClaimLine $line) => $this->isListed(['school_year' => $line->claim->schoolYear, 'program' => $line->claim->discountType], $schoolYearId, $discountTypeId))
            ->groupBy('government_claim_id');

        return [
            'as_of' => $this->asOf,
            'rows' => $listedRows->map(fn (array $row) => $this->formatRow($row))->all(),
            'totals' => $this->buildTotals($listedRows),
            'aging' => (new GovernmentClaimAgingBuilder($this->asOf))->build($openLinesByClaim),
            'tie_out' => $this->buildTieOut(PaymentAllocation::sumAmounts($allRows->pluck('outstanding'))),
        ];
    }

    /** @return Collection<string, BigDecimal> "year|student" => government amount, only above zero */
    private function loadAssessedAmounts(): Collection
    {
        return Assessment::query()
            ->currentOn($this->asOf)
            ->with('discounts')
            ->get()
            ->mapWithKeys(fn (Assessment $assessment) => [$assessment->school_year_id.'|'.$assessment->student_id => GovernmentClaimEligibility::sumGovernmentAmount($assessment)])
            ->filter(fn (BigDecimal $amount) => $amount->isPositive());
    }

    /** @return Collection<int, GovernmentClaimLine> */
    private function loadClaimedLines(): Collection
    {
        return GovernmentClaimLine::query()
            ->whereHas('claim', fn (Builder $claimQuery) => $claimQuery
                ->whereIn('status', GovernmentClaim::CLAIMED_STATUSES)
                ->whereDate('submitted_at', '<=', $this->asOf))
            ->with(['claim.schoolYear', 'claim.discountType'])
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, GovernmentClaimLine>  $claimedLines
     * @return array<string, true> "year|student|type" => claimed
     */
    private function buildClaimedKeys(Collection $claimedLines): array
    {
        return $claimedLines
            ->mapWithKeys(fn (GovernmentClaimLine $line) => [$line->claim->school_year_id.'|'.$line->student_id.'|'.$line->claim->discount_type_id => true])
            ->all();
    }

    /**
     * @param  Collection<string, BigDecimal>  $assessedByStudent
     * @param  array<string, true>  $claimedKeys
     */
    private function sumAssessed(Collection $assessedByStudent, array $claimedKeys): void
    {
        $typeIds = $this->loadTypeIds();

        foreach ($assessedByStudent as $studentKey => $amount) {
            $typeId = $typeIds[$studentKey] ?? null;
            [$schoolYearId] = explode('|', $studentKey);
            $this->addToRow((int) $schoolYearId, $typeId, 'assessed', $amount);

            if ($typeId === null || ! isset($claimedKeys[$studentKey.'|'.$typeId])) {
                $this->addToRow((int) $schoolYearId, $typeId, 'unclaimed', $amount);
            }
        }
    }

    /** @return array<string, int> "year|student" => government type id */
    private function loadTypeIds(): array
    {
        return StudentDiscount::query()
            ->join('discount_types', 'discount_types.id', '=', 'student_discounts.discount_type_id')
            ->where('discount_types.source', DiscountType::SOURCE_GOVERNMENT)
            ->get(['student_discounts.school_year_id', 'student_discounts.student_id', 'student_discounts.discount_type_id'])
            ->mapWithKeys(fn (StudentDiscount $held) => [$held->school_year_id.'|'.$held->student_id => $held->discount_type_id])
            ->all();
    }

    /**
     * @param  Collection<int, GovernmentClaimLine>  $claimedLines
     * @param  Collection<string, BigDecimal>  $assessedByStudent
     */
    private function sumLines(Collection $claimedLines, Collection $assessedByStudent): void
    {
        $paidLineIds = $this->listPaidLineIds();

        foreach ($claimedLines as $line) {
            $schoolYearId = $line->claim->school_year_id;
            $typeId = $line->claim->discount_type_id;
            $currentAmount = $assessedByStudent->get($schoolYearId.'|'.$line->student_id, BigDecimal::zero());
            $this->addToRow($schoolYearId, $typeId, 'claimed', BigDecimal::of($line->claimed_amount));
            $this->addToRow($schoolYearId, $typeId, 'claim_difference', $currentAmount->minus($line->claimed_amount));

            if ($this->isDisallowedAsOf($line)) {
                $this->addToRow($schoolYearId, $typeId, 'disallowed', BigDecimal::of($line->claimed_amount));
            } elseif (! in_array($line->id, $paidLineIds, true)) {
                $this->addToRow($schoolYearId, $typeId, 'open', BigDecimal::of($line->claimed_amount));
            }
        }
    }

    /** @return list<int> */
    private function listPaidLineIds(): array
    {
        return $this->paidLineIds ??= DB::table('government_collection_lines')
            ->whereIn('government_collection_id', $this->queryValidCollections()->select('government_collections.id'))
            ->pluck('government_claim_line_id')
            ->map(fn ($lineId) => (int) $lineId)
            ->all();
    }

    private function sumCollections(): void
    {
        foreach ($this->queryValidCollections()->with('claim')->get() as $collection) {
            $this->addToRow($collection->claim->school_year_id, $collection->claim->discount_type_id, 'collected', BigDecimal::of($collection->amount));
        }
    }

    /** @return Builder<GovernmentCollection> */
    private function queryValidCollections(): Builder
    {
        return GovernmentCollection::query()
            ->whereDate('government_collections.collection_date', '<=', $this->asOf)
            ->where(fn (Builder $voidQuery) => $voidQuery
                ->whereNull('government_collections.voided_at')
                ->orWhereDate('government_collections.voided_at', '>', $this->asOf));
    }

    private function isDisallowedAsOf(GovernmentClaimLine $line): bool
    {
        if ($line->disallowed_at === null || $line->disallowed_at->toDateString() > $this->asOf) {
            return false;
        }

        return $line->isDisallowed() || $line->disallow_undone_at?->toDateString() > $this->asOf;
    }

    /**
     * @param  Collection<int, GovernmentClaimLine>  $claimedLines
     * @return Collection<int, GovernmentClaimLine>
     */
    private function listOpenLines(Collection $claimedLines): Collection
    {
        $paidLineIds = $this->listPaidLineIds();

        return $claimedLines->reject(fn (GovernmentClaimLine $line) => $this->isDisallowedAsOf($line) || in_array($line->id, $paidLineIds, true))->values();
    }

    private function addToRow(int $schoolYearId, ?int $typeId, string $column, BigDecimal $amount): void
    {
        $rowKey = $schoolYearId.'|'.($typeId ?? self::NO_PROGRAM_KEY);
        $this->rowSums[$rowKey] ??= ['school_year_id' => $schoolYearId, 'type_id' => $typeId, ...array_fill_keys(self::SUM_COLUMNS, BigDecimal::zero())];
        $this->rowSums[$rowKey][$column] = $this->rowSums[$rowKey][$column]->plus($amount);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function buildRows(): Collection
    {
        $schoolYears = SchoolYear::whereIn('id', array_column($this->rowSums, 'school_year_id'))->get()->keyBy('id');
        $programs = DiscountType::whereIn('id', array_filter(array_column($this->rowSums, 'type_id')))->get()->keyBy('id');

        return collect($this->rowSums)
            ->map(fn (array $sums) => [
                ...$sums,
                'school_year' => $schoolYears->get($sums['school_year_id']),
                'program' => $sums['type_id'] === null ? null : $programs->get($sums['type_id']),
                'outstanding' => $sums['assessed']->minus($sums['collected'])->minus($sums['disallowed']),
            ])
            ->sortBy(fn (array $row) => [$row['school_year']->start_date->toDateString(), $row['program'] === null ? 1 : 0, $row['program']?->name, $row['school_year_id'], $row['type_id']])
            ->values();
    }

    /** @param  array<string, mixed>  $row */
    private function isListed(array $row, ?int $schoolYearId, ?int $discountTypeId): bool
    {
        $isYearMatch = $schoolYearId === null || $row['school_year']->id === $schoolYearId;
        $isTypeMatch = $discountTypeId === null || $row['program']?->id === $discountTypeId;

        return $isYearMatch && $isTypeMatch;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function formatRow(array $row): array
    {
        return [
            'school_year' => $row['school_year']->only(['id', 'name']),
            'program' => $row['program']?->only(['id', 'name']),
            'assessed_total' => AccountBalanceCalculator::formatAmount($row['assessed']),
            'claimed_total' => AccountBalanceCalculator::formatAmount($row['claimed']),
            'collected_total' => AccountBalanceCalculator::formatAmount($row['collected']),
            'disallowed_total' => AccountBalanceCalculator::formatAmount($row['disallowed']),
            'unclaimed_total' => AccountBalanceCalculator::formatAmount($row['unclaimed']),
            'open_total' => AccountBalanceCalculator::formatAmount($row['open']),
            'claim_difference_total' => AccountBalanceCalculator::formatAmount($row['claim_difference']),
            'outstanding_total' => AccountBalanceCalculator::formatAmount($row['outstanding']),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $listedRows
     * @return array<string, string>
     */
    private function buildTotals(Collection $listedRows): array
    {
        $totals = [];

        foreach ([...self::SUM_COLUMNS, 'outstanding'] as $column) {
            $totals[$column.'_total'] = AccountBalanceCalculator::formatAmount(PaymentAllocation::sumAmounts($listedRows->pluck($column)));
        }

        return $totals;
    }

    /** @return array<string, mixed> */
    private function buildTieOut(BigDecimal $subledgerTotal): array
    {
        $receivableAccount = PostingMapping::loadAccountsByPurpose()->get(PostingMapping::PURPOSE_RECEIVABLE_GOVERNMENT);
        $formattedTotal = AccountBalanceCalculator::formatAmount($subledgerTotal);

        if ($receivableAccount === null) {
            return ['subledger_total' => $formattedTotal, 'gl_balance' => null, 'difference' => null, 'is_mapped' => false];
        }

        $glBalance = AccountBalanceCalculator::calculateBalanceAsOf($receivableAccount, $this->asOf);

        return [
            'subledger_total' => $formattedTotal,
            'gl_balance' => AccountBalanceCalculator::formatAmount($glBalance),
            'difference' => AccountBalanceCalculator::formatAmount($subledgerTotal->minus($glBalance)),
            'is_mapped' => true,
        ];
    }
}
