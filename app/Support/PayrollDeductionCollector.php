<?php

namespace App\Support;

use App\Models\PayItemType;
use App\Models\PayrollDeferral;
use App\Models\PayrollRunAdjustment;
use App\Models\PayrollRunItem;
use Brick\Math\BigDecimal;

/**
 * Deductions come in two steps. addClaims() lists every claim at its full amount, before contributions and tax need the flagged and taxable figures;
 * apply() then collects the claims from what the pay covers, in claim order, and defers the rest.
 */
class PayrollDeductionCollector
{
    public const NEGATIVE_NET_BLOCKER = 'negative_net';

    public const DEFERRED_WARNING = 'deferred_deductions';

    public function __construct(private readonly PayrollEmployeeInputs $inputs, private readonly PayrollRunContext $context) {}

    // claim order: earlier deferrals, recurring deductions, benefit premiums, adjustment deductions, then loans
    public function addClaims(PayrollLineDraft $draft): void
    {
        $run = $this->context->run;

        if ($run->isSettlingLedgers()) {
            $this->addDeferralClaims($draft);
        }

        if ($run->isRegular()) {
            $this->addRecurringClaims($draft);
            $this->addBenefitClaims($draft);
        }

        $this->addAdjustmentClaims($draft);

        if ($run->isSettlingLedgers()) {
            $this->addLoanClaims($draft);
        }
    }

    public function apply(PayrollLineDraft $draft): void
    {
        $totals = $draft->buildLineAttributes();
        $available = BigDecimal::of($totals['gross_pay'])->minus($totals['employee_shares'])->minus($totals['withholding_tax']);

        if ($available->isNegative()) {
            $draft->addBlocker(self::NEGATIVE_NET_BLOCKER);
            $available = BigDecimal::zero();
        }

        foreach ($draft->listItems() as $index => $item) {
            if ($item['kind'] !== PayrollRunItem::KIND_DEDUCTION) {
                continue;
            }

            $claim = BigDecimal::of($item['amount']);
            $collected = BigDecimal::min($claim, $available);
            $available = $available->minus($collected);
            $draft->setItemAmounts($index, ['amount' => AssessmentCalculator::formatMoney($collected), 'deferred_amount' => AssessmentCalculator::formatMoney($claim->minus($collected))]);

            if ($collected->isLessThan($claim)) {
                $draft->addWarning(self::DEFERRED_WARNING);
            }
        }
    }

    private function addDeferralClaims(PayrollLineDraft $draft): void
    {
        /** @var PayrollDeferral $deferral */
        foreach ($this->inputs->deferrals as $deferral) {
            $original = $deferral->item;
            $draft->addItem([
                'kind' => PayrollRunItem::KIND_DEDUCTION,
                'source' => PayrollRunItem::SOURCE_DEFERRED,
                'code' => $original->code,
                'name' => $original->name,
                'pay_item_type_id' => $original->pay_item_type_id,
                'account_id' => $original->account_id,
                'taxable' => $original->taxable,
                ...$original->only(PayItemType::FLAG_ATTRIBUTES),
                'amount' => AssessmentCalculator::formatMoney(BigDecimal::of($deferral->amount)),
                'remarks' => $original->remarks,
            ]);
        }
    }

    private function addRecurringClaims(PayrollLineDraft $draft): void
    {
        foreach ($this->inputs->recurringItems as $recurring) {
            if ($recurring['kind'] !== PayItemType::KIND_DEDUCTION || ! BigDecimal::of($recurring['amount'])->isPositive()) {
                continue;
            }

            $draft->addItem([
                ...PayrollRunContext::describeItemType($recurring['pay_item_type']),
                'kind' => PayrollRunItem::KIND_DEDUCTION,
                'source' => PayrollRunItem::SOURCE_RECURRING,
                'amount' => $recurring['amount'],
                'employee_recurring_item_id' => $recurring['recurring_item_id'],
            ]);
        }
    }

    private function addBenefitClaims(PayrollLineDraft $draft): void
    {
        foreach ($this->inputs->benefitPremiums as $premium) {
            if (! BigDecimal::of($premium['employee_amount'])->isPositive()) {
                continue;
            }

            $draft->addItem([
                ...PayrollRunContext::describeItemType($premium['pay_item_type']),
                'kind' => PayrollRunItem::KIND_DEDUCTION,
                'source' => PayrollRunItem::SOURCE_BENEFIT,
                'amount' => $premium['employee_amount'],
                'remarks' => $premium['label'],
                'benefit_enrollment_id' => $premium['benefit_enrollment_id'],
            ]);
        }
    }

    private function addAdjustmentClaims(PayrollLineDraft $draft): void
    {
        /** @var PayrollRunAdjustment $adjustment */
        foreach ($this->inputs->adjustments as $adjustment) {
            if ($adjustment->payItemType->kind !== PayItemType::KIND_DEDUCTION) {
                continue;
            }

            $draft->addItem([
                ...PayrollRunContext::describeItemType($adjustment->payItemType),
                'kind' => PayrollRunItem::KIND_DEDUCTION,
                'source' => PayrollRunItem::SOURCE_ADJUSTMENT,
                'amount' => AssessmentCalculator::formatMoney(BigDecimal::of($adjustment->amount)),
                'remarks' => $adjustment->reason,
            ]);
        }
    }

    private function addLoanClaims(PayrollLineDraft $draft): void
    {
        foreach ($this->inputs->loanAmortizations as $amortization) {
            $draft->addItem([
                ...PayrollRunContext::describeItemType($amortization['pay_item_type']),
                'kind' => PayrollRunItem::KIND_DEDUCTION,
                'source' => PayrollRunItem::SOURCE_LOAN,
                'amount' => $amortization['amount'],
                'employee_loan_id' => $amortization['employee_loan_id'],
            ]);
        }
    }
}
