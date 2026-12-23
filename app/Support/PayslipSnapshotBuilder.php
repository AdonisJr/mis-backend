<?php

namespace App\Support;

use App\Models\LeaveBalance;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use Brick\Math\BigDecimal;

/** The live figures a payslip shows beyond the frozen line, read once when the payslip is first generated. */
class PayslipSnapshotBuilder
{
    private const YEAR_START_FORMAT = '%d-01-01';

    private const YEAR_TO_DATE_COLUMNS = ['gross_pay', 'withholding_tax', 'employee_shares'];

    public function __construct(private readonly PayrollRunLine $line) {}

    /**
     * @return array{position_title: string|null, loan_balances: array<int, string>, leave_balances: list<array{leave_type: string, available: string}>, year_to_date: array<string, string>}
     */
    public function build(): array
    {
        return [
            'position_title' => $this->line->employee->position?->title,
            'loan_balances' => $this->buildLoanBalances(),
            'leave_balances' => $this->buildLeaveBalances(),
            'year_to_date' => $this->buildYearToDate(),
        ];
    }

    /** @return array<int, string> */
    private function buildLoanBalances(): array
    {
        $loanIds = $this->line->items->pluck('employee_loan_id')->filter()->unique()->all();
        $loanBalances = [];

        foreach ($this->line->employee->loans->whereIn('id', $loanIds) as $loan) {
            $loanBalances[$loan->id] = AssessmentCalculator::formatMoney($loan->calculateAvailableBalance());
        }

        return $loanBalances;
    }

    /** @return list<array{leave_type: string, available: string}> */
    private function buildLeaveBalances(): array
    {
        $payYear = $this->line->run->pay_date->year;

        return $this->line->employee->leaveBalances
            ->where('year', $payYear)
            ->sortBy('leave_type_id')
            ->map(fn (LeaveBalance $balance) => ['leave_type' => $balance->leaveType->name, 'available' => (string) $balance->findAvailable()])
            ->values()
            ->all();
    }

    /** @return array<string, string> */
    private function buildYearToDate(): array
    {
        $run = $this->line->run;
        $payDate = $run->pay_date->toDateString();
        $earlierLines = PayrollRunLine::query()
            ->where('employee_id', $this->line->employee_id)
            ->whereHas('run', fn ($runQuery) => $runQuery
                ->whereIn('payroll_runs.status', PayrollRun::LOCKING_STATUSES)
                ->whereDate('payroll_runs.pay_date', '>=', sprintf(self::YEAR_START_FORMAT, $run->pay_date->year))
                ->where(fn ($orderQuery) => $orderQuery
                    ->whereDate('payroll_runs.pay_date', '<', $payDate)
                    ->orWhere(fn ($sameDayQuery) => $sameDayQuery->whereDate('payroll_runs.pay_date', $payDate)->where('payroll_runs.id', '<=', $run->id))))
            ->get(self::YEAR_TO_DATE_COLUMNS);
        $yearToDate = [];

        foreach (self::YEAR_TO_DATE_COLUMNS as $column) {
            $total = $earlierLines->reduce(fn (BigDecimal $sum, PayrollRunLine $earlierLine) => $sum->plus($earlierLine->getAttribute($column)), BigDecimal::zero());
            $yearToDate[$column] = AssessmentCalculator::formatMoney($total);
        }

        return $yearToDate;
    }
}
