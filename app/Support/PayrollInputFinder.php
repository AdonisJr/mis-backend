<?php

namespace App\Support;

use App\Models\BenefitEnrollment;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeRecurringItem;
use App\Models\PayPeriod;
use App\Models\PaySchedule;
use Brick\Math\BigDecimal;

/**
 * Entry point for MIS-54 payroll: the recurring items and loan amortizations that apply to one employee in one pay period.
 * It does not check the employee's schedule or status; MIS-54 picks the employees.
 *
 * findRecurringItems(): list<{recurring_item_id, pay_item_type_id, kind, code, amount}>
 * findLoanAmortizations(): list<{employee_loan_id, pay_item_type_id, code, amount, balance}>
 * findBenefitPremiums(): list<{benefit_enrollment_id, label, employee_amount, employer_amount}>
 * Amounts are 2-decimal strings; every list is ordered by id.
 */
class PayrollInputFinder
{
    public function __construct(private readonly Employee $employee, private readonly PayPeriod $period) {}

    /** @return list<array{recurring_item_id: int, pay_item_type_id: int, kind: string, code: string, amount: string}> */
    public function findRecurringItems(): array
    {
        $periodStart = $this->period->start_date->toDateString();
        $periodEnd = $this->period->end_date->toDateString();
        $recurringItems = $this->employee->recurringItems()
            ->with('payItemType')
            ->whereDate('start_date', '<=', $periodEnd)
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', $periodStart))
            ->orderBy('id')
            ->get();

        return $recurringItems
            ->filter(fn (EmployeeRecurringItem $item) => $this->isCutoffMatching($item))
            ->map(fn (EmployeeRecurringItem $item) => [
                'recurring_item_id' => $item->id,
                'pay_item_type_id' => $item->pay_item_type_id,
                'kind' => $item->payItemType->kind,
                'code' => $item->payItemType->code,
                'amount' => AssessmentCalculator::formatMoney($this->calculateItemAmount($item)),
            ])
            ->values()
            ->all();
    }

    /** @return list<array{employee_loan_id: int, pay_item_type_id: int, code: string, amount: string, balance: string}> */
    public function findLoanAmortizations(): array
    {
        $loans = $this->employee->loans()
            ->with('payItemType')
            ->where('status', EmployeeLoan::STATUS_ACTIVE)
            ->where('balance', '>', 0)
            ->whereDate('start_date', '<=', $this->period->end_date->toDateString())
            ->whereDoesntHave('payments', fn ($query) => $query->where('pay_period_id', $this->period->id))
            ->orderBy('id')
            ->get();

        return $loans->map(fn (EmployeeLoan $loan) => $this->describeLoan($loan))
            ->filter(fn (array $amortization) => BigDecimal::of($amortization['amount'])->isPositive())
            ->values()
            ->all();
    }

    // the dates alone decide: an enrollment that touches the period is charged in full, at the rate in force on the period end
    /** @return list<array{benefit_enrollment_id: int, label: string, employee_amount: string, employer_amount: string}> */
    public function findBenefitPremiums(): array
    {
        $enrollments = $this->employee->benefitEnrollments()
            ->with(['plan.rates', 'dependents'])
            ->startedBy($this->period->end_date->toDateString())
            ->notEndedBefore($this->period->start_date->toDateString())
            ->orderBy('id')
            ->get();
        $share = new PayPeriodShare($this->period);

        return $enrollments->map(fn (BenefitEnrollment $enrollment) => $this->describeBenefitPremium($enrollment, $share))
            ->filter()
            ->values()
            ->all();
    }

    /** @return array{benefit_enrollment_id: int, label: string, employee_amount: string, employer_amount: string}|null null when the plan has no rate yet */
    private function describeBenefitPremium(BenefitEnrollment $enrollment, PayPeriodShare $share): ?array
    {
        $rate = $enrollment->plan->findRateOn($this->period->end_date);

        if ($rate === null) {
            return null;
        }

        $monthly = (new BenefitPremiumCalculator($rate))->calculate($enrollment->dependents->count());

        return [
            'benefit_enrollment_id' => $enrollment->id,
            'label' => $enrollment->plan->formatLabel(),
            'employee_amount' => AssessmentCalculator::formatMoney($share->splitMonthlyAmount(BigDecimal::of($monthly['employee_share']))),
            'employer_amount' => AssessmentCalculator::formatMoney($share->splitMonthlyAmount(BigDecimal::of($monthly['employer_share']))),
        ];
    }

    /** @return array{employee_loan_id: int, pay_item_type_id: int, code: string, amount: string, balance: string} */
    private function describeLoan(EmployeeLoan $loan): array
    {
        // an approved run that is not paid yet already holds part of the balance
        $amount = BigDecimal::min(BigDecimal::of($loan->amortization), $loan->calculateAvailableBalance());

        return [
            'employee_loan_id' => $loan->id,
            'pay_item_type_id' => $loan->pay_item_type_id,
            'code' => $loan->payItemType->code,
            'amount' => AssessmentCalculator::formatMoney($amount),
            'balance' => $loan->balance,
        ];
    }

    private function isCutoffMatching(EmployeeRecurringItem $item): bool
    {
        if ($item->cutoff === EmployeeRecurringItem::CUTOFF_EVERY) {
            return true;
        }

        // first and second cut-offs exist only on a semi-monthly schedule
        return $this->period->paySchedule->frequency === PaySchedule::FREQUENCY_SEMI_MONTHLY
            && $this->period->cutoff_index === EmployeeRecurringItem::CUTOFF_INDEXES[$item->cutoff];
    }

    private function calculateItemAmount(EmployeeRecurringItem $item): BigDecimal
    {
        $amount = BigDecimal::of($item->amount);

        // a first or second cut-off item belongs to one period, so it takes the whole monthly amount
        if ($item->amount_basis === EmployeeRecurringItem::AMOUNT_BASIS_PER_PERIOD || $item->cutoff !== EmployeeRecurringItem::CUTOFF_EVERY) {
            return $amount;
        }

        return (new PayPeriodShare($this->period))->splitMonthlyAmount($amount);
    }
}
