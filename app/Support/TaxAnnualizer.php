<?php

namespace App\Support;

use App\Models\PayItemType;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use App\Models\PreviousEmployerIncome;
use App\Models\TaxAnnualization;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/** The annual tax of one employee and year: the year's approved lines, the previous employer's figures and the current line (MIS-57 D6). */
class TaxAnnualizer
{
    public const FREQUENCY_ANNUAL = 'annual';

    /** @param Collection<int, PayrollRunLine> $yearLines the employee's locked lines paid in the year, with their items */
    public function __construct(
        private readonly WithholdingTaxCalculator $withholding,
        private readonly Collection $yearLines,
        private readonly ?PreviousEmployerIncome $previousIncome,
    ) {}

    /** @return array<string, string> keyed by TaxAnnualization::FIGURE_ATTRIBUTES */
    public function annualize(BigDecimal $currentTaxablePay): array
    {
        $presentTaxable = $this->sumLines('taxable_pay')->plus($currentTaxablePay);
        $presentWithheld = $this->sumLines('withholding_tax')->minus($this->sumPaidRefunds());
        $previousTaxable = BigDecimal::of($this->previousIncome?->taxable_compensation ?? '0');
        $previousWithheld = BigDecimal::of($this->previousIncome?->tax_withheld ?? '0');
        $annualTaxable = $presentTaxable->plus($previousTaxable);
        $annualTax = BigDecimal::of($this->withholding->calculateTax((string) $annualTaxable, self::FREQUENCY_ANNUAL));
        $totalWithheld = $presentWithheld->plus($previousWithheld);
        $difference = $annualTax->minus($totalWithheld);

        $figures = [
            $presentTaxable, $presentWithheld, $previousTaxable, $previousWithheld,
            $annualTaxable, $annualTax, $totalWithheld,
            BigDecimal::max($difference, BigDecimal::zero()),
            BigDecimal::max($difference->negated(), BigDecimal::zero()),
        ];

        return array_combine(TaxAnnualization::FIGURE_ATTRIBUTES, array_map(fn (BigDecimal $figure) => AssessmentCalculator::formatMoney($figure), $figures));
    }

    private function sumLines(string $column): BigDecimal
    {
        return $this->yearLines->reduce(fn (BigDecimal $total, PayrollRunLine $line) => $total->plus($line->getAttribute($column)), BigDecimal::zero());
    }

    // a refund already paid is no tax withheld any more
    private function sumPaidRefunds(): BigDecimal
    {
        $refundItems = $this->yearLines->flatMap(fn (PayrollRunLine $line) => $line->items)
            ->filter(fn (PayrollRunItem $item) => $item->code === PayItemType::CODE_TAX_REFUND && $item->kind === PayrollRunItem::KIND_EARNING);

        return $refundItems->reduce(fn (BigDecimal $total, PayrollRunItem $item) => $total->plus($item->amount), BigDecimal::zero());
    }
}
