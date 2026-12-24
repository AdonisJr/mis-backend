<?php

namespace App\Support;

use App\Models\PayItemType;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/** The compensation split of 1601-C and 2316 over posted lines; a deferred carry-over item never counts and every other item counts in full. */
class PayrollCompensationBreakdown
{
    public const MWE_BASIC_CODES = [PayItemType::CODE_BASIC, PayItemType::CODE_ABSENCES, PayItemType::CODE_TARDINESS];

    public const MWE_PREMIUM_CODES = [PayrollRunContext::CODE_OVERTIME, PayrollRunContext::CODE_HOLIDAY_PAY, PayrollRunContext::CODE_NIGHT_DIFF];

    public const BREAKDOWN_KEYS = [
        'gross_compensation', 'mwe_basic', 'mwe_premiums', 'thirteenth_month_and_other_benefits', 'de_minimis',
        'employee_shares', 'other_non_taxable', 'total_non_taxable', 'taxable_compensation',
    ];

    private const SUMMED_KEYS = ['gross_compensation', 'mwe_basic', 'mwe_premiums', 'thirteenth_month_and_other_benefits', 'de_minimis', 'employee_shares', 'taxable_compensation'];

    /** @var array<string, BigDecimal> */
    private array $sums;

    private BigDecimal $taxWithheld;

    private BigDecimal $taxRefunds;

    public function __construct()
    {
        $this->sums = array_fill_keys(self::SUMMED_KEYS, BigDecimal::zero());
        $this->taxWithheld = BigDecimal::zero();
        $this->taxRefunds = BigDecimal::zero();
    }

    /** @param Collection<int, PayrollRunLine> $lines each line's items must be loaded */
    public function addLines(Collection $lines): self
    {
        foreach ($lines as $line) {
            $this->addLine($line);
        }

        return $this;
    }

    /** @return array<string, string> the BREAKDOWN_KEYS in order */
    public function describe(): array
    {
        $totalNonTaxable = $this->sums['gross_compensation']->minus($this->sums['taxable_compensation']);
        $namedParts = $this->sums['mwe_basic']->plus($this->sums['mwe_premiums'])->plus($this->sums['thirteenth_month_and_other_benefits'])
            ->plus($this->sums['de_minimis'])->plus($this->sums['employee_shares']);
        $figures = [...$this->sums, 'other_non_taxable' => $totalNonTaxable->minus($namedParts), 'total_non_taxable' => $totalNonTaxable];

        return array_map(
            fn (string $key) => AccountBalanceCalculator::formatAmount($figures[$key]),
            array_combine(self::BREAKDOWN_KEYS, self::BREAKDOWN_KEYS),
        );
    }

    public function sumTaxWithheld(): BigDecimal
    {
        return $this->taxWithheld;
    }

    public function sumTaxRefunds(): BigDecimal
    {
        return $this->taxRefunds;
    }

    private function addLine(PayrollRunLine $line): void
    {
        $this->sums['taxable_compensation'] = $this->sums['taxable_compensation']->plus($line->taxable_pay);
        $isMinimumWageEarner = (bool) $line->is_minimum_wage_earner;

        foreach ($line->items->where('source', '!=', PayrollRunItem::SOURCE_DEFERRED) as $item) {
            $this->addItem($item, $isMinimumWageEarner);
        }
    }

    private function addItem(PayrollRunItem $item, bool $isMinimumWageEarner): void
    {
        if ($item->kind === PayrollRunItem::KIND_TAX) {
            $this->taxWithheld = $this->taxWithheld->plus($item->amount);

            return;
        }

        if ($item->kind === PayrollRunItem::KIND_EMPLOYEE_SHARE && ! $isMinimumWageEarner) {
            $this->sums['employee_shares'] = $this->sums['employee_shares']->plus($this->findFullAmount($item));

            return;
        }

        if (in_array($item->kind, [PayrollRunItem::KIND_EARNING, PayrollRunItem::KIND_ATTENDANCE], true)) {
            $this->addCompensation($item, $isMinimumWageEarner);
        }
    }

    private function addCompensation(PayrollRunItem $item, bool $isMinimumWageEarner): void
    {
        if ($item->code === PayItemType::CODE_TAX_REFUND) {
            $this->taxRefunds = $this->taxRefunds->plus($item->amount);

            return;
        }

        $signedAmount = $this->findSignedAmount($item);
        $this->sums['gross_compensation'] = $this->sums['gross_compensation']->plus($signedAmount);

        if ($isMinimumWageEarner) {
            $this->addMinimumWageAmount($item);
        }

        if ($item->code === PayItemType::CODE_THIRTEENTH_MONTH) {
            $this->sums['thirteenth_month_and_other_benefits'] = $this->sums['thirteenth_month_and_other_benefits']->plus($signedAmount);
        }

        if ($item->kind === PayrollRunItem::KIND_EARNING && $item->taxable === PayItemType::TAXABLE_DE_MINIMIS) {
            $this->sums['de_minimis'] = $this->sums['de_minimis']->plus($signedAmount);
        }
    }

    private function addMinimumWageAmount(PayrollRunItem $item): void
    {
        $partKey = match (true) {
            in_array($item->code, self::MWE_BASIC_CODES, true) => 'mwe_basic',
            in_array($item->code, self::MWE_PREMIUM_CODES, true) => 'mwe_premiums',
            default => null,
        };

        if ($partKey !== null) {
            $this->sums[$partKey] = $this->sums[$partKey]->plus($this->findSignedAmount($item));
        }
    }

    private function findFullAmount(PayrollRunItem $item): BigDecimal
    {
        return BigDecimal::of($item->amount)->plus($item->deferred_amount);
    }

    // attendance deductions lower the compensation
    private function findSignedAmount(PayrollRunItem $item): BigDecimal
    {
        $fullAmount = $this->findFullAmount($item);

        return $item->kind === PayrollRunItem::KIND_ATTENDANCE ? $fullAmount->negated() : $fullAmount;
    }
}
