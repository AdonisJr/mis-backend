<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * Compares each line with the same employee's last approved regular run of the same cut-off (same schedule, same cut-off index, earlier period).
 * An employee who was excluded last time is compared with the run before. An off-cycle run, or a regular run with no such earlier run, has no comparison.
 */
class PayrollVarianceChecker
{
    public const FLAG_NET_CHANGE = 'net_change';

    public const FLAG_NEW_EMPLOYEE = 'new_employee';

    private const PERCENT_SCALE = 2;

    private const PERCENT_BASE = 100;

    /** @var Collection<int, PayrollRun>|null */
    private ?Collection $candidateRuns = null;

    /** @var Collection<int, PayrollRunLine>|null each employee's latest line in the candidate runs */
    private ?Collection $previousLines = null;

    public function __construct(private readonly PayrollRun $run) {}

    public function findPreviousNet(PayrollRunLine $line): ?string
    {
        return $this->loadPreviousLines()->get($line->employee_id)?->net_pay;
    }

    // signed, 2 decimals; null with no previous net or one of 0
    public function calculateChangePercent(PayrollRunLine $line): ?string
    {
        $previousNet = $this->findPreviousNet($line);

        if ($previousNet === null || BigDecimal::of($previousNet)->isZero()) {
            return null;
        }

        $change = BigDecimal::of($line->net_pay)->minus($previousNet)->multipliedBy(self::PERCENT_BASE);

        return (string) $change->dividedBy($previousNet, self::PERCENT_SCALE, RoundingMode::HalfUp);
    }

    /** @return list<string> the review flags of a line that come from the comparison and its figures */
    public function listFlags(PayrollRunLine $line): array
    {
        $flags = [];
        $isComparable = $this->loadCandidateRuns()->isNotEmpty();

        if ($isComparable && $this->isNetChanged($line)) {
            $flags[] = self::FLAG_NET_CHANGE;
        }

        if ($isComparable && $this->findPreviousNet($line) === null) {
            $flags[] = self::FLAG_NEW_EMPLOYEE;
        }

        if (BigDecimal::of($line->net_pay)->isZero()) {
            $flags[] = 'zero_net';
        }

        return $flags;
    }

    /** @return list<array{employee: Employee, previous_net_pay: string}> employees of the latest earlier run who have no line here */
    public function listMissingEmployees(): array
    {
        $latestRun = $this->loadCandidateRuns()->first();

        if ($latestRun === null) {
            return [];
        }

        $currentIds = $this->run->lines()->pluck('employee_id')->all();
        $missingLines = $latestRun->lines()->whereNotIn('employee_id', $currentIds)->get();
        $employees = Employee::with('department')->whereIn('id', $missingLines->pluck('employee_id'))->get()->keyBy('id');

        return $missingLines
            ->map(fn (PayrollRunLine $line) => ['employee' => $employees->get($line->employee_id), 'previous_net_pay' => $line->net_pay])
            ->sortBy(fn (array $missing) => [$missing['employee']->last_name, $missing['employee']->first_name, $missing['employee']->id])
            ->values()
            ->all();
    }

    // above 20 percent either way (exactly 20.00 is not flagged), or any move away from a previous net of 0
    private function isNetChanged(PayrollRunLine $line): bool
    {
        $previousNet = $this->findPreviousNet($line);

        if ($previousNet === null) {
            return false;
        }

        if (BigDecimal::of($previousNet)->isZero()) {
            return ! BigDecimal::of($line->net_pay)->isZero();
        }

        return BigDecimal::of($this->calculateChangePercent($line))->abs()->isGreaterThan(config('payroll.net_change_percent'));
    }

    /** @return Collection<int, PayrollRun> newest period first */
    private function loadCandidateRuns(): Collection
    {
        if ($this->candidateRuns !== null) {
            return $this->candidateRuns;
        }

        if (! $this->run->isRegular()) {
            return $this->candidateRuns = collect();
        }

        $period = $this->run->payPeriod;

        return $this->candidateRuns = PayrollRun::locking()
            ->join('pay_periods', 'pay_periods.id', '=', 'payroll_runs.pay_period_id')
            ->where('payroll_runs.type', PayrollRun::TYPE_REGULAR)
            ->where('pay_periods.pay_schedule_id', $period->pay_schedule_id)
            ->where('pay_periods.cutoff_index', $period->cutoff_index)
            ->whereDate('pay_periods.start_date', '<', $period->start_date->toDateString())
            ->orderByDesc('pay_periods.start_date')
            ->orderByDesc('payroll_runs.id')
            ->get(['payroll_runs.*']);
    }

    /** @return Collection<int, PayrollRunLine> */
    private function loadPreviousLines(): Collection
    {
        if ($this->previousLines !== null) {
            return $this->previousLines;
        }

        $candidateRuns = $this->loadCandidateRuns();
        $runRank = $candidateRuns->pluck('id')->flip();
        $lines = PayrollRunLine::whereIn('payroll_run_id', $candidateRuns->pluck('id'))
            ->whereIn('employee_id', $this->run->lines()->select('employee_id'))
            ->get();

        // candidate runs are ordered newest first, so the lowest rank is each employee's latest line
        return $this->previousLines = $lines
            ->sortBy(fn (PayrollRunLine $line) => $runRank->get($line->payroll_run_id))
            ->unique('employee_id')
            ->keyBy('employee_id');
    }
}
