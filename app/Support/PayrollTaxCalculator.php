<?php

namespace App\Support;

use App\Models\PayItemType;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use Brick\Math\BigDecimal;

/** The line's taxable pay and its withholding tax; an off-cycle line is taxed on top of the month's earlier taxable pay (D16). */
class PayrollTaxCalculator
{
    public const CODE_WITHHOLDING_TAX = 'WITHHOLDING_TAX';

    public const REFUND_REMARK = 'Annualized tax refund %d';

    // a minimum wage earner's basic pay and its statutory premiums are exempt from tax
    private const EXEMPT_CODES = [
        PayItemType::CODE_BASIC, PayItemType::CODE_ABSENCES, PayItemType::CODE_TARDINESS,
        PayrollRunContext::CODE_OVERTIME, PayrollRunContext::CODE_HOLIDAY_PAY, PayrollRunContext::CODE_NIGHT_DIFF,
    ];

    public function __construct(private readonly PayrollEmployeeInputs $inputs, private readonly PayrollRunContext $context) {}

    public function apply(PayrollLineDraft $draft): void
    {
        $taxablePay = $this->calculateTaxablePay($draft);
        $draft->setAttribute('taxable_pay', AssessmentCalculator::formatMoney($taxablePay));
        $draft->setAttribute('withholding_version_id', $this->context->withholding->getVersionId());

        if ($this->context->run->isAnnualizing()) {
            $this->applyAnnualTax($taxablePay, $draft);

            return;
        }

        $taxAmount = $this->context->run->isRegular() ? $this->calculateRegularTax($taxablePay, $draft) : $this->calculateOffCycleTax($taxablePay);

        if ($taxAmount->isPositive()) {
            $draft->addItem([
                'kind' => PayrollRunItem::KIND_TAX,
                'source' => PayrollRunItem::SOURCE_STATUTORY,
                'code' => self::CODE_WITHHOLDING_TAX,
                'name' => 'Withholding tax',
                'amount' => AssessmentCalculator::formatMoney($taxAmount),
                'statutory_table_version_id' => $this->context->withholding->getVersionId(),
            ]);
        }
    }

    // the annual tax replaces the D16 tax: more tax due is withheld from this line, less is refunded to it (MIS-57 D6)
    private function applyAnnualTax(BigDecimal $taxablePay, PayrollLineDraft $draft): void
    {
        $annualizer = new TaxAnnualizer($this->context->withholding, $this->inputs->yearLines, $this->inputs->previousIncome);
        $figures = $annualizer->annualize($taxablePay);
        $draft->setAnnualization($figures);

        if (BigDecimal::of($figures['additional_tax'])->isPositive()) {
            $draft->addItem([
                'kind' => PayrollRunItem::KIND_TAX,
                'source' => PayrollRunItem::SOURCE_STATUTORY,
                'code' => self::CODE_WITHHOLDING_TAX,
                'name' => 'Withholding tax',
                'amount' => $figures['additional_tax'],
                'statutory_table_version_id' => $this->context->withholding->getVersionId(),
            ]);
        }

        if (BigDecimal::of($figures['tax_refund'])->isPositive()) {
            $draft->addItem([
                ...PayrollRunContext::describeItemType($this->context->findType(PayItemType::CODE_TAX_REFUND)),
                'kind' => PayrollRunItem::KIND_EARNING,
                'source' => PayrollRunItem::SOURCE_COMPUTED,
                'amount' => $figures['tax_refund'],
                'remarks' => sprintf(self::REFUND_REMARK, $this->context->run->findPurposeYear()),
            ]);
        }
    }

    private function calculateTaxablePay(PayrollLineDraft $draft): BigDecimal
    {
        $isExempting = (bool) $draft->getAttribute('is_minimum_wage_earner');
        $taxablePay = BigDecimal::zero();

        foreach ($draft->listItems() as $item) {
            $isCounted = $item['source'] !== PayrollRunItem::SOURCE_DEFERRED && ! ($isExempting && in_array($item['code'], self::EXEMPT_CODES, true));
            $taxablePay = $taxablePay->plus($isCounted ? $this->findTaxableEffect($item) : BigDecimal::zero());
        }

        return BigDecimal::max($taxablePay, BigDecimal::zero());
    }

    // taxable earnings add, taxable attendance and deductions subtract in full, and every employee share subtracts
    /** @param array<string, mixed> $item */
    private function findTaxableEffect(array $item): BigDecimal
    {
        $fullAmount = BigDecimal::of($item['amount'])->plus($item['deferred_amount']);
        $isTaxable = $item['taxable'] === PayItemType::TAXABLE_YES;

        return match ($item['kind']) {
            PayrollRunItem::KIND_EARNING => $isTaxable ? $fullAmount : BigDecimal::zero(),
            PayrollRunItem::KIND_ATTENDANCE, PayrollRunItem::KIND_DEDUCTION => $isTaxable ? $fullAmount->negated() : BigDecimal::zero(),
            PayrollRunItem::KIND_EMPLOYEE_SHARE => $fullAmount->negated(),
            default => BigDecimal::zero(),
        };
    }

    private function calculateRegularTax(BigDecimal $taxablePay, PayrollLineDraft $draft): BigDecimal
    {
        $frequency = (string) $draft->getAttribute('pay_frequency');

        return BigDecimal::of($this->context->withholding->calculateTax((string) $taxablePay, $frequency));
    }

    private function calculateOffCycleTax(BigDecimal $taxablePay): BigDecimal
    {
        $monthLines = $this->inputs->monthLines;
        $latestRegular = $monthLines
            ->filter(fn (PayrollRunLine $line) => $line->run->type === PayrollRun::TYPE_REGULAR)
            ->sortBy([fn (PayrollRunLine $first, PayrollRunLine $second) => [$first->run->pay_date->toDateString(), $first->id] <=> [$second->run->pay_date->toDateString(), $second->id]])
            ->last();
        $frequency = $latestRegular?->pay_frequency ?? $this->inputs->paySchedule?->frequency;

        if ($frequency === null) {
            return BigDecimal::zero();
        }

        $base = $monthLines->reduce(fn (BigDecimal $total, PayrollRunLine $line) => $this->isBaseLine($line, $latestRegular) ? $total->plus($line->taxable_pay) : $total, BigDecimal::zero());
        $withholding = $this->context->withholding;
        $taxOnTotal = BigDecimal::of($withholding->calculateTax((string) $base->plus($taxablePay), $frequency));
        $taxOnBase = BigDecimal::of($withholding->calculateTax((string) $base, $frequency));

        return BigDecimal::max($taxOnTotal->minus($taxOnBase), BigDecimal::zero());
    }

    // the month's latest regular line and every off-cycle line make up the taxable base
    private function isBaseLine(PayrollRunLine $line, ?PayrollRunLine $latestRegular): bool
    {
        return $line->run->type === PayrollRun::TYPE_OFF_CYCLE || $line->id === $latestRegular?->id;
    }
}
