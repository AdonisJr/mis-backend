<?php

namespace App\Support;

use App\Models\PayItemType;
use App\Models\PayrollRunAdjustment;
use App\Models\PayrollRunItem;
use Brick\Math\BigDecimal;

/** Turns one employee's loaded inputs into a line draft; it runs no query and no write. */
class PayrollLineCalculator
{
    public const BENEFIT_EMPLOYER_NAME = 'Benefit premium (employer)';

    public function __construct(private readonly PayrollRunContext $context) {}

    public function calculate(PayrollEmployeeInputs $inputs): PayrollLineDraft
    {
        $draft = new PayrollLineDraft($inputs, $this->context);
        $this->addSetupBlockers($inputs, $draft);

        if ($draft->isBlocked()) {
            return $draft;
        }

        $collector = new PayrollDeductionCollector($inputs, $this->context);

        if ($this->context->run->isRegular()) {
            (new PayrollEarningsCalculator($inputs, $this->context))->apply($draft);
            (new PayrollPremiumCalculator($inputs, $this->context))->apply($draft);
            (new PayrollCarryOverCalculator($inputs, $this->context))->apply($draft);
            $this->addRecurringEarnings($inputs, $draft);
        }

        if ($this->context->run->purpose !== null) {
            (new PayrollYearEndEarnings($inputs, $this->context))->apply($draft);
        }

        $this->addAdjustmentEarnings($inputs, $draft);
        $collector->addClaims($draft);

        if ($this->context->run->isRegular()) {
            (new PayrollContributionCalculator($inputs, $this->context))->apply($draft);
            $this->addBenefitEmployerCosts($inputs, $draft);
        }

        (new PayrollTaxCalculator($inputs, $this->context))->apply($draft);
        $collector->apply($draft);

        return $draft;
    }

    private function addSetupBlockers(PayrollEmployeeInputs $inputs, PayrollLineDraft $draft): void
    {
        $periodEnd = $this->context->period?->end_date->toDateString();
        $isRegular = $this->context->run->isRegular();
        $hasRate = $inputs->rateChanges->contains(fn ($change) => $change->effective_date->toDateString() <= $periodEnd);

        foreach ([
            'missing_pay_basis' => $isRegular && $inputs->employee->pay_basis === null,
            'missing_rate' => $isRegular && ! $hasRate,
            'missing_work_schedule' => $isRegular && $inputs->workAssignments->isEmpty(),
            'missing_pay_schedule' => $inputs->paySchedule === null,
        ] as $blocker => $isRaised) {
            if ($isRaised) {
                $draft->addBlocker($blocker);
            }
        }
    }

    private function addRecurringEarnings(PayrollEmployeeInputs $inputs, PayrollLineDraft $draft): void
    {
        foreach ($inputs->recurringItems as $recurring) {
            if ($recurring['kind'] !== PayItemType::KIND_EARNING || ! BigDecimal::of($recurring['amount'])->isPositive()) {
                continue;
            }

            $draft->addItem([
                ...PayrollRunContext::describeItemType($recurring['pay_item_type']),
                'kind' => PayrollRunItem::KIND_EARNING,
                'source' => PayrollRunItem::SOURCE_RECURRING,
                'amount' => $recurring['amount'],
                'employee_recurring_item_id' => $recurring['recurring_item_id'],
            ]);
        }
    }

    // benefit_enrollment_id stays out of the draft's item defaults, so lines without benefits keep their fingerprints and computed runs still approve
    private function addBenefitEmployerCosts(PayrollEmployeeInputs $inputs, PayrollLineDraft $draft): void
    {
        foreach ($inputs->benefitPremiums as $premium) {
            if (! BigDecimal::of($premium['employer_amount'])->isPositive()) {
                continue;
            }

            $draft->addItem([
                ...PayrollRunContext::describeItemType($premium['pay_item_type']),
                'kind' => PayrollRunItem::KIND_EMPLOYER_COST,
                'source' => PayrollRunItem::SOURCE_BENEFIT,
                'name' => self::BENEFIT_EMPLOYER_NAME,
                'amount' => $premium['employer_amount'],
                'remarks' => $premium['label'],
                'benefit_enrollment_id' => $premium['benefit_enrollment_id'],
            ]);
        }
    }

    private function addAdjustmentEarnings(PayrollEmployeeInputs $inputs, PayrollLineDraft $draft): void
    {
        /** @var PayrollRunAdjustment $adjustment */
        foreach ($inputs->adjustments as $adjustment) {
            if ($adjustment->payItemType->kind !== PayItemType::KIND_EARNING) {
                continue;
            }

            $draft->addItem([
                ...PayrollRunContext::describeItemType($adjustment->payItemType),
                'kind' => PayrollRunItem::KIND_EARNING,
                'source' => PayrollRunItem::SOURCE_ADJUSTMENT,
                'amount' => AssessmentCalculator::formatMoney(BigDecimal::of($adjustment->amount)),
                'remarks' => $adjustment->reason,
            ]);
        }
    }
}
