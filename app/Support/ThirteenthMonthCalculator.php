<?php

namespace App\Support;

use App\Models\PayItemType;
use App\Models\PayrollRunItem;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** The 13th month pay math of one employee and year; it makes no query. */
class ThirteenthMonthCalculator
{
    public const ITEM_ATTRIBUTES = ['code', 'kind', 'source', 'is_thirteenth_month_basic', 'amount', 'deferred_amount'];

    public const MONTHS_PER_YEAR = 12;

    /**
     * @param  list<array<string, mixed>>  $yearItems  the items of the year's locked lines, plus the draft's own items; see ITEM_ATTRIBUTES
     */
    public function __construct(private readonly array $yearItems, private readonly string $ceiling) {}

    // flagged earnings; a collected deferral is the same money as the claim it settles, so it is skipped
    public function sumBasicPay(): BigDecimal
    {
        return $this->sumItems(fn (array $item) => $item['kind'] === PayrollRunItem::KIND_EARNING && $this->isFlaggedBasic($item), fn (array $item) => BigDecimal::of($item['amount']));
    }

    // flagged attendance and deductions, each in full before any deferral
    public function sumBasicDeductions(): BigDecimal
    {
        return $this->sumItems(
            fn (array $item) => $item['kind'] !== PayrollRunItem::KIND_EARNING && $this->isFlaggedBasic($item),
            fn (array $item) => BigDecimal::of($item['amount'])->plus($item['deferred_amount']),
        );
    }

    public function calculateEntitlement(): BigDecimal
    {
        $base = BigDecimal::max($this->sumBasicPay()->minus($this->sumBasicDeductions()), BigDecimal::zero());

        return $base->dividedBy(self::MONTHS_PER_YEAR, AssessmentCalculator::MONEY_SCALE, RoundingMode::HalfUp);
    }

    public function sumPaid(): BigDecimal
    {
        return $this->sumPaidItems(PayItemType::THIRTEENTH_MONTH_CODES);
    }

    public function sumExemptPaid(): BigDecimal
    {
        return $this->sumPaidItems([PayItemType::CODE_THIRTEENTH_MONTH]);
    }

    // with a percent: that share of the entitlement, but never more than what is left
    public function calculateDue(?int $percent): BigDecimal
    {
        $remaining = BigDecimal::max($this->calculateEntitlement()->minus($this->sumPaid()), BigDecimal::zero());

        if ($percent === null) {
            return $remaining;
        }

        return BigDecimal::min(AssessmentCalculator::calculatePercent($this->calculateEntitlement(), (string) $percent), $remaining);
    }

    /** @return array{exempt: BigDecimal, taxable: BigDecimal} the amount split by the exempt room the ceiling still leaves */
    public function splitExempt(BigDecimal $amount): array
    {
        $room = BigDecimal::max(BigDecimal::of($this->ceiling)->minus($this->sumExemptPaid()), BigDecimal::zero());
        $exempt = BigDecimal::min($amount, $room);

        return ['exempt' => $exempt, 'taxable' => $amount->minus($exempt)];
    }

    /** @return array<string, string> */
    public function describe(?int $percent): array
    {
        $due = $this->calculateDue($percent);
        $split = $this->splitExempt($due);

        return [
            'basic_pay' => AssessmentCalculator::formatMoney($this->sumBasicPay()),
            'basic_deductions' => AssessmentCalculator::formatMoney($this->sumBasicDeductions()),
            'thirteenth_month_basic' => AssessmentCalculator::formatMoney($this->sumBasicPay()->minus($this->sumBasicDeductions())),
            'entitlement' => AssessmentCalculator::formatMoney($this->calculateEntitlement()),
            'paid_to_date' => AssessmentCalculator::formatMoney($this->sumPaid()),
            'due' => AssessmentCalculator::formatMoney($due),
            'exempt' => AssessmentCalculator::formatMoney($split['exempt']),
            'taxable' => AssessmentCalculator::formatMoney($split['taxable']),
        ];
    }

    /** @param array<string, mixed> $item */
    private function isFlaggedBasic(array $item): bool
    {
        return (bool) $item['is_thirteenth_month_basic'] && $item['source'] !== PayrollRunItem::SOURCE_DEFERRED;
    }

    /** @param list<string> $codes */
    private function sumPaidItems(array $codes): BigDecimal
    {
        return $this->sumItems(fn (array $item) => $item['kind'] === PayrollRunItem::KIND_EARNING && in_array($item['code'], $codes, true), fn (array $item) => BigDecimal::of($item['amount']));
    }

    private function sumItems(callable $isCounted, callable $readAmount): BigDecimal
    {
        $total = BigDecimal::zero();

        foreach ($this->yearItems as $item) {
            $total = $isCounted($item) ? $total->plus($readAmount($item)) : $total;
        }

        return $total;
    }
}
