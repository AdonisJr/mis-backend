<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceEntry;
use App\Models\PayPeriod;
use App\Models\PayrollCarriedDay;
use App\Models\PayrollDeferral;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\TaxExemptionCeiling;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** What a final pay run would settle for one separated employee, and where the 30-day due date stands. */
class FinalPaySummaryBuilder
{
    public const DUE_DAYS = 30;

    private readonly CarbonImmutable $separationDate;

    public function __construct(private readonly Employee $employee)
    {
        $this->separationDate = CarbonImmutable::instance($employee->separation_date);
    }

    /** @return array<string, mixed> */
    public function build(): array
    {
        $dueDate = $this->separationDate->addDays(self::DUE_DAYS);
        $today = CarbonImmutable::today();

        return [
            'employee' => $this->employee->loadMissing('department')->describeBrief(),
            'separation_date' => $this->separationDate->toDateString(),
            'due_date' => $dueDate->toDateString(),
            'days_remaining' => (int) $today->diffInDays($dueDate, false),
            'is_overdue' => $today->greaterThan($dueDate),
            'salary_paid_through' => $this->findSalaryPaidThrough(),
            'thirteenth_month' => $this->describeThirteenthMonth(),
            'leave_conversions' => $this->listLeaveConversions(),
            'loans' => $this->listLoans(),
            'open_deferral_total' => $this->sumOpenDeferrals(),
            'open_carried_days' => $this->countOpenCarriedDays(),
            'final_pay_run' => $this->describeFinalPayRun(),
        ];
    }

    // the end of the latest pay period an approved regular run paid the employee for
    private function findSalaryPaidThrough(): ?string
    {
        $periodIds = PayrollRun::query()->locking()
            ->where('type', PayrollRun::TYPE_REGULAR)
            ->whereHas('lines', fn ($lineQuery) => $lineQuery->where('employee_id', $this->employee->id))
            ->select('pay_period_id');
        $latestEnd = PayPeriod::whereIn('id', $periodIds)->max('end_date');

        return $latestEnd === null ? null : substr((string) $latestEnd, 0, 10);
    }

    /** @return array<string, string> */
    private function describeThirteenthMonth(): array
    {
        $year = $this->separationDate->year;
        $yearEnd = CarbonImmutable::create($year, 12, 31);
        $ceiling = TaxExemptionCeiling::findInForce(TaxExemptionCeiling::KEY_THIRTEENTH_MONTH_AND_OTHER_BENEFITS, $yearEnd);

        if ($ceiling === null) {
            throw ValidationException::withMessages(['tax_exemption_ceilings' => sprintf(PayrollRunContext::MISSING_CEILING_MESSAGE, $yearEnd->toDateString())]);
        }

        $yearLines = PayrollRunLine::with('items')->where('employee_id', $this->employee->id)->lockedInPayYear($year)->get();

        return (new ThirteenthMonthCalculator(PayrollYearEndEarnings::buildYearItems($yearLines), (string) $ceiling->amount))->describe(null);
    }

    /** @return list<array<string, mixed>> */
    private function listLeaveConversions(): array
    {
        $rateChange = $this->employee->findRateChangeOn($this->separationDate);
        $rate = $rateChange === null ? null : new PayrollRate($rateChange->pay_basis, (string) $rateChange->rate);
        $balances = LeaveBalance::with('leaveType')
            ->where('employee_id', $this->employee->id)
            ->where('year', $this->separationDate->year)
            ->whereHas('leaveType', fn ($typeQuery) => $typeQuery->where('is_cash_convertible', true))
            ->whereDoesntHave('entries', fn ($entryQuery) => $entryQuery->where('entry_key', LeaveBalanceEntry::KEY_CASH_CONVERSION))
            ->orderBy('leave_type_id')
            ->get()
            ->filter(fn (LeaveBalance $balance) => $balance->findAvailable()->isPositive());

        return $balances->map(fn (LeaveBalance $balance) => [
            'leave_type' => ['id' => $balance->leaveType->id, 'code' => $balance->leaveType->code, 'name' => $balance->leaveType->name],
            'days' => (string) $balance->findAvailable(),
            'daily_rate' => $rate === null ? null : (string) $rate->getDailyRate(),
            'amount' => $rate === null ? null : PayrollYearEndEarnings::calculateLeaveAmount((string) $balance->findAvailable(), $rate),
        ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function listLoans(): array
    {
        $loans = EmployeeLoan::with('payItemType')->where('employee_id', $this->employee->id)->where('status', EmployeeLoan::STATUS_ACTIVE)->orderBy('id')->get();

        return $loans->map(fn (EmployeeLoan $loan) => [
            'id' => $loan->id,
            'pay_item_type' => ['code' => $loan->payItemType->code, 'name' => $loan->payItemType->name],
            'balance' => $loan->balance,
            'available_balance' => AssessmentCalculator::formatMoney($loan->calculateAvailableBalance()),
        ])->all();
    }

    private function sumOpenDeferrals(): string
    {
        $deferrals = PayrollDeferral::where('employee_id', $this->employee->id)->whereNull('collected_line_id')->pluck('amount');

        return AssessmentCalculator::formatMoney($deferrals->reduce(fn (BigDecimal $total, string $amount) => $total->plus($amount), BigDecimal::zero()));
    }

    private function countOpenCarriedDays(): int
    {
        return PayrollCarriedDay::where('employee_id', $this->employee->id)
            ->whereNull('settled_line_id')
            ->whereDate('date', '<=', $this->separationDate->toDateString())
            ->count();
    }

    /** @return array{id: int, run_number: string|null, status: string}|null */
    private function describeFinalPayRun(): ?array
    {
        $run = PayrollRun::liveFinalPayFor($this->employee->id)->latest('id')->first();

        return $run === null ? null : ['id' => $run->id, 'run_number' => $run->run_number, 'status' => $run->status];
    }
}
