<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeRecurringItem;
use App\Models\PayPeriod;
use App\Models\PaySchedule;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * Entry point for MIS-54 payroll: the recurring items and loan amortizations that apply to one employee in one pay period.
 * It does not check the employee's schedule or status; MIS-54 picks the employees.
 *
 * findRecurringItems(): list<{recurring_item_id, pay_item_type_id, kind, code, amount}>
 * findLoanAmortizations(): list<{employee_loan_id, pay_item_type_id, code, amount, balance}>
 * Amounts are 2-decimal strings; both lists are ordered by id.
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

        return $loans->map(fn (EmployeeLoan $loan) => [
            'employee_loan_id' => $loan->id,
            'pay_item_type_id' => $loan->pay_item_type_id,
            'code' => $loan->payItemType->code,
            'amount' => AssessmentCalculator::formatMoney($loan->calculateAmortizationDue()),
            'balance' => $loan->balance,
        ])->all();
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

        if ($item->amount_basis === EmployeeRecurringItem::AMOUNT_BASIS_PER_PERIOD) {
            return $amount;
        }

        $periodCount = $this->countMonthPeriods($item);
        $share = $amount->dividedBy($periodCount, AssessmentCalculator::MONEY_SCALE, RoundingMode::HalfUp);

        // the last period of the month takes the rounding remainder, so the shares add up to the monthly amount
        return $this->period->cutoff_index >= $periodCount ? $amount->minus($share->multipliedBy($periodCount - 1)) : $share;
    }

    private function countMonthPeriods(EmployeeRecurringItem $item): int
    {
        if ($item->cutoff !== EmployeeRecurringItem::CUTOFF_EVERY) {
            return 1;
        }

        $monthStart = CarbonImmutable::instance($this->period->end_date)->startOfMonth();

        return (new PayPeriodGenerator($this->period->paySchedule))->countPeriodsInMonth($monthStart);
    }
}
