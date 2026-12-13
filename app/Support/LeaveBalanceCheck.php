<?php

namespace App\Support;

use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/** Decides whether a balance-based request is covered: when it is filed (net of pending requests) and when it is approved (on the locked rows). */
class LeaveBalanceCheck
{
    public const SHORTFALL_MESSAGE = 'Only %s day(s) of %s are left for %d after pending requests; this request needs %s.';

    /** @var array<int, string> what was left per year at the last filing check, for the message */
    private array $remainingByYear = [];

    /** @var list<string>|null */
    private ?array $workingDates = null;

    /** @param LeaveRequest $draftRequest unsaved or locked, with employee_id, leave_type_id, start_date, end_date, days_by_year, employee and leaveType set */
    public function __construct(private readonly LeaveRequest $draftRequest) {}

    // filing: covered minus the employee's other pending requests of the type
    public function findShortYear(): ?int
    {
        $pendingDays = self::indexPendingDays([$this->draftRequest->employee_id])[$this->draftRequest->employee_id][$this->draftRequest->leave_type_id] ?? [];
        $balances = $this->loadBalances();

        foreach ($this->draftRequest->days_by_year as $year => $days) {
            $remaining = $this->findCovered($balances[(int) $year] ?? null, (int) $year)->minus($pendingDays[(int) $year] ?? '0');
            $this->remainingByYear[(int) $year] = (string) $remaining->toScale(2);

            if ($remaining->isLessThan($days)) {
                return (int) $year;
            }
        }

        return null;
    }

    /**
     * approval: covered on the locked rows, with no pending deduction because this request holds its own reservation
     *
     * @param  array<int, LeaveBalance>  $lockedBalances  keyed by year
     */
    public function findUncoveredYear(array $lockedBalances): ?int
    {
        foreach ($this->draftRequest->days_by_year as $year => $days) {
            if ($this->findCovered($lockedBalances[(int) $year] ?? null, (int) $year)->isLessThan($days)) {
                return (int) $year;
            }
        }

        return null;
    }

    // a later year also counts the credits its not-yet-processed due dates will give
    public function findCovered(?LeaveBalance $balance, int $year): BigDecimal
    {
        $available = $balance === null ? BigDecimal::zero() : $balance->findAvailable();

        return $year > CarbonImmutable::today()->year ? $available->plus($this->projectCredits($balance, $year)) : $available;
    }

    public function buildShortfallMessage(int $year): string
    {
        return sprintf(
            self::SHORTFALL_MESSAGE,
            $this->remainingByYear[$year] ?? '0.00',
            $this->draftRequest->leaveType->name,
            $year,
            $this->draftRequest->days_by_year[$year],
        );
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array<int, array<int, array<int, string>>> [employeeId][leaveTypeId][year] => pending days
     */
    public static function indexPendingDays(array $employeeIds): array
    {
        $pendingDays = [];
        $pendingRequests = LeaveRequest::whereIn('employee_id', $employeeIds)
            ->where('status', LeaveRequest::STATUS_PENDING)
            ->get(['employee_id', 'leave_type_id', 'days_by_year']);

        foreach ($pendingRequests as $pendingRequest) {
            foreach ($pendingRequest->days_by_year as $year => $days) {
                $current = $pendingDays[$pendingRequest->employee_id][$pendingRequest->leave_type_id][(int) $year] ?? '0';
                $pendingDays[$pendingRequest->employee_id][$pendingRequest->leave_type_id][(int) $year] = (string) BigDecimal::of($current)->plus($days)->toScale(2);
            }
        }

        return $pendingDays;
    }

    /** @return array<int, LeaveBalance> */
    private function loadBalances(): array
    {
        return LeaveBalance::where('employee_id', $this->draftRequest->employee_id)
            ->where('leave_type_id', $this->draftRequest->leave_type_id)
            ->whereIn('year', array_keys($this->draftRequest->days_by_year))
            ->get()
            ->keyBy('year')
            ->all();
    }

    // the credits the type would still give in the year, up to the request's last working date of that year, under the cap
    private function projectCredits(?LeaveBalance $balance, int $year): BigDecimal
    {
        $leaveType = $this->draftRequest->leaveType;

        if (! $leaveType->isAccruing()) {
            return BigDecimal::zero();
        }

        $lastWorkingDate = $this->findLastWorkingDateOf($year);
        $dueDates = $lastWorkingDate === null ? [] : $leaveType->listDueDates($lastWorkingDate);
        $capLeft = $this->findCapLeft($leaveType, $balance);
        $projected = BigDecimal::zero();

        foreach ($dueDates as $dueDate) {
            $credit = $dueDate->year === $year ? $leaveType->findDueCredit($this->draftRequest->employee, $dueDate) : null;
            $credit = $credit !== null && $capLeft !== null ? BigDecimal::min($credit, BigDecimal::max($capLeft, BigDecimal::zero())) : $credit;
            $projected = $projected->plus($credit ?? BigDecimal::zero());
            $capLeft = $capLeft === null || $credit === null ? $capLeft : $capLeft->minus($credit);
        }

        return $projected;
    }

    private function findCapLeft(LeaveType $leaveType, ?LeaveBalance $balance): ?BigDecimal
    {
        if ($leaveType->accrual_cap_days === null) {
            return null;
        }

        return BigDecimal::of($leaveType->accrual_cap_days)->minus($balance === null ? '0' : $balance->accrued);
    }

    private function findLastWorkingDateOf(int $year): ?CarbonImmutable
    {
        $yearDates = array_filter($this->findWorkingDates(), fn (string $workingDate) => (int) substr($workingDate, 0, 4) === $year);

        return $yearDates === [] ? null : CarbonImmutable::parse(max($yearDates));
    }

    /** @return list<string> */
    private function findWorkingDates(): array
    {
        return $this->workingDates ??= (new LeaveDayCounter($this->draftRequest->employee))->listWorkingDates(
            $this->draftRequest->start_date->toImmutable(),
            $this->draftRequest->end_date->toImmutable(),
        );
    }
}
