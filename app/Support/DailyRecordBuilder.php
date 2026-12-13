<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployeeDailyRecord;
use App\Models\EmployeeTimeLog;
use App\Models\EmployeeWorkSchedule;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PayPeriod;
use App\Models\TimeCorrection;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Re-derives and stores the daily records of some employees over a date range, then returns the stored rows.
 * It writes on read by design: any change to taps, schedules, holidays, corrections or overtime shows on the next read.
 */
class DailyRecordBuilder
{
    private const UPSERT_CHUNK_SIZE = 500;

    private const DATE_FORMAT = 'Y-m-d';

    /** @var Collection<int, Employee> */
    private readonly Collection $employeeList;

    private readonly CarbonImmutable $buildTo;

    /** @var array<int, array<string, Collection<int, EmployeeTimeLog>>> */
    private array $logsByEmployee = [];

    /** @var array<int, array<string, TimeCorrection>> */
    private array $correctionsByEmployee = [];

    /** @var array<int, array<string, int>> */
    private array $overtimeByEmployee = [];

    /** @var array<int, list<LeaveRequest>> */
    private array $paidLeaveByEmployee = [];

    /** @var array<string, true> */
    private array $payHolidayDates = [];

    /** @var Collection<int, Collection<int, EmployeeWorkSchedule>> */
    private Collection $assignmentsByEmployee;

    /** @var array<int, array<string, EmployeeDailyRecord>> */
    private array $storedByEmployee = [];

    /** @var list<array{start: string, end: string, members: array<int, int>}>|null */
    private ?array $lockedPeriods = null;

    /** @var list<array<string, mixed>> */
    private array $pendingRows = [];

    /** @var Collection<int, Collection<string, EmployeeDailyRecord>> */
    private Collection $builtRecords;

    /** @var array<int, list<string>> */
    private array $staleDatesByEmployee = [];

    /** @param iterable<Employee> $employees */
    public function __construct(iterable $employees, private readonly CarbonImmutable $dateFrom, private readonly CarbonImmutable $dateTo)
    {
        $this->employeeList = collect($employees)->values();
        $this->buildTo = $this->dateTo->min(CarbonImmutable::today());
        $this->assignmentsByEmployee = collect();
        $this->builtRecords = collect();
    }

    /** @return Collection<int, Collection<string, EmployeeDailyRecord>> the stored rows keyed by employee id, then by Y-m-d date */
    public function build(): Collection
    {
        if ($this->employeeList->isEmpty()) {
            return $this->builtRecords;
        }

        $this->loadInputs();

        foreach ($this->employeeList as $employee) {
            $this->rebuildEmployee($employee);
        }

        $this->flushRows();
        $this->builtRecords = $this->loadStoredRecords();

        return $this->builtRecords;
    }

    /** @return Collection<int, EmployeeDailyRecord> the employee's built records, oldest date first; empty before build() */
    public function findRecords(Employee $employee): Collection
    {
        return $this->builtRecords->get($employee->id, collect())->sortKeys()->values();
    }

    public function isLockedOn(Employee $employee, CarbonInterface $date): bool
    {
        $dateKey = $date->format(self::DATE_FORMAT);

        foreach ($this->findLockedPeriods() as $lockedPeriod) {
            if ($lockedPeriod['start'] <= $dateKey && $lockedPeriod['end'] >= $dateKey && isset($lockedPeriod['members'][$employee->id])) {
                return true;
            }
        }

        return false;
    }

    private function loadInputs(): void
    {
        $employeeIds = $this->employeeList->pluck('id')->all();
        $this->storedByEmployee = $this->indexStoredRecords($employeeIds);

        if ($this->buildTo->lessThan($this->dateFrom)) {
            return;
        }

        $this->loadLogs($employeeIds);
        $this->loadCorrectionsAndOvertime($employeeIds);
        $this->loadAssignments($employeeIds);
        $this->loadPaidLeave($employeeIds);
        $this->payHolidayDates = Holiday::whereDate('date', '>=', $this->dateFrom->toDateString())
            ->whereDate('date', '<=', $this->buildTo->toDateString())
            ->whereIn('type', Holiday::PAY_HOLIDAY_TYPES)
            ->get()
            ->mapWithKeys(fn (Holiday $holiday) => [$holiday->date->toDateString() => true])
            ->all();
    }

    /** @param list<int> $employeeIds */
    private function loadLogs(array $employeeIds): void
    {
        $this->logsByEmployee = EmployeeTimeLog::whereIn('employee_id', $employeeIds)
            ->whereDate('date', '>=', $this->dateFrom->toDateString())
            ->whereDate('date', '<=', $this->buildTo->addDay()->toDateString())
            ->orderBy('scanned_at')
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $employeeLogs) => $employeeLogs->groupBy(fn (EmployeeTimeLog $log) => $log->date->toDateString())->all())
            ->all();
    }

    /** @param list<int> $employeeIds */
    private function loadCorrectionsAndOvertime(array $employeeIds): void
    {
        $this->correctionsByEmployee = TimeCorrection::whereIn('employee_id', $employeeIds)
            ->where('status', TimeCorrection::STATUS_APPROVED)
            ->whereDate('date', '>=', $this->dateFrom->toDateString())
            ->whereDate('date', '<=', $this->buildTo->toDateString())
            ->orderBy('decided_at')
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $corrections) => $corrections->keyBy(fn (TimeCorrection $correction) => $correction->date->toDateString())->all())
            ->all();

        $this->overtimeByEmployee = OvertimeRequest::whereIn('employee_id', $employeeIds)
            ->where('status', OvertimeRequest::STATUS_APPROVED)
            ->whereDate('date', '>=', $this->dateFrom->toDateString())
            ->whereDate('date', '<=', $this->buildTo->toDateString())
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $requests) => $requests->groupBy(fn (OvertimeRequest $request) => $request->date->toDateString())->map(fn (Collection $dateRequests) => $dateRequests->sum(fn (OvertimeRequest $request) => $request->countMinutes()))->all())
            ->all();
    }

    /** @param list<int> $employeeIds */
    private function loadPaidLeave(array $employeeIds): void
    {
        $this->paidLeaveByEmployee = LeaveRequest::whereIn('employee_id', $employeeIds)
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->where('is_paid', true)
            ->whereDate('start_date', '<=', $this->buildTo->toDateString())
            ->whereDate('end_date', '>=', $this->dateFrom->toDateString())
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $leaveRequests) => $leaveRequests->all())
            ->all();
    }

    private function findPaidLeave(Employee $employee, string $dateKey): ?LeaveRequest
    {
        foreach ($this->paidLeaveByEmployee[$employee->id] ?? [] as $leaveRequest) {
            if ($leaveRequest->coversDate($dateKey)) {
                return $leaveRequest;
            }
        }

        return null;
    }

    /** @param list<int> $employeeIds */
    private function loadAssignments(array $employeeIds): void
    {
        $this->assignmentsByEmployee = EmployeeWorkSchedule::whereIn('employee_id', $employeeIds)
            ->whereDate('effective_from', '<=', $this->buildTo->toDateString())
            ->with('workSchedule.days')
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id');
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array<int, array<string, EmployeeDailyRecord>>
     */
    private function indexStoredRecords(array $employeeIds): array
    {
        return EmployeeDailyRecord::whereIn('employee_id', $employeeIds)
            ->whereDate('date', '>=', $this->dateFrom->toDateString())
            ->whereDate('date', '<=', $this->dateTo->toDateString())
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $records) => $records->keyBy('date')->all())
            ->all();
    }

    private function rebuildEmployee(Employee $employee): void
    {
        for ($date = $this->dateFrom; $date->lessThanOrEqualTo($this->buildTo); $date = $date->addDay()) {
            $this->rebuildDate($employee, $date);
        }
    }

    private function rebuildDate(Employee $employee, CarbonImmutable $date): void
    {
        $dateKey = $date->toDateString();

        if ($this->hasFinalLockedRecord($employee, $date)) {
            return;
        }

        $assignment = $this->findAssignment($employee, $dateKey);

        if ($assignment === null || $this->isAfterSeparation($employee, $dateKey)) {
            $this->staleDatesByEmployee[$employee->id][] = $dateKey;

            return;
        }

        $this->pendingRows[] = $this->buildRow($employee, $date, $assignment);
    }

    // a locked date keeps its stored row once that row was built after the day ended; a half-day row from the day itself is rebuilt
    private function hasFinalLockedRecord(Employee $employee, CarbonImmutable $date): bool
    {
        $dateKey = $date->toDateString();
        $storedRecord = $this->storedByEmployee[$employee->id][$dateKey] ?? null;

        if ($storedRecord === null || ! $this->isLockedOn($employee, $date)) {
            return false;
        }

        return $storedRecord->updated_at->toDateString() > $dateKey;
    }

    private function findAssignment(Employee $employee, string $dateKey): ?EmployeeWorkSchedule
    {
        $employeeAssignments = $this->assignmentsByEmployee->get($employee->id);

        return $employeeAssignments?->last(fn (EmployeeWorkSchedule $assignment) => $assignment->effective_from->toDateString() <= $dateKey);
    }

    private function isAfterSeparation(Employee $employee, string $dateKey): bool
    {
        return $employee->separation_date !== null && $dateKey > $employee->separation_date->toDateString();
    }

    /** @return array<string, mixed> */
    private function buildRow(Employee $employee, CarbonImmutable $date, EmployeeWorkSchedule $assignment): array
    {
        $dateKey = $date->toDateString();
        $employeeLogs = $this->logsByEmployee[$employee->id] ?? [];
        $deriver = new DailyRecordDeriver(
            date: $date,
            assignment: $assignment,
            isPayHoliday: isset($this->payHolidayDates[$dateKey]),
            logs: $employeeLogs[$dateKey] ?? collect(),
            hasNextDayCarryOver: $this->hasCarryOverFirstLog($employeeLogs[$date->addDay()->toDateString()] ?? null),
            correction: $this->correctionsByEmployee[$employee->id][$dateKey] ?? null,
            approvedOvertimeMinutes: $this->overtimeByEmployee[$employee->id][$dateKey] ?? 0,
            isToday: $date->isSameDay(CarbonImmutable::today()),
            paidLeave: $this->findPaidLeave($employee, $dateKey),
        );
        $now = now();

        return [...$deriver->derive(), 'employee_id' => $employee->id, 'date' => $dateKey, 'created_at' => $now, 'updated_at' => $now];
    }

    /** @param Collection<int, EmployeeTimeLog>|null $nextDayLogs */
    private function hasCarryOverFirstLog(?Collection $nextDayLogs): bool
    {
        $firstLog = $nextDayLogs?->first();

        return $firstLog !== null
            && $firstLog->direction === EmployeeTimeLog::DIRECTION_OUT
            && $firstLog->scanned_at->format('H:i:s') < EmployeeTimeLog::CARRYOVER_CUTOFF.':00';
    }

    private function flushRows(): void
    {
        foreach ($this->staleDatesByEmployee as $employeeId => $staleDates) {
            EmployeeDailyRecord::where('employee_id', $employeeId)->whereIn('date', $staleDates)->delete();
        }

        foreach (array_chunk($this->pendingRows, self::UPSERT_CHUNK_SIZE) as $rowChunk) {
            EmployeeDailyRecord::upsert($rowChunk, ['employee_id', 'date'], [...EmployeeDailyRecord::DERIVED_ATTRIBUTES, 'updated_at']);
        }
    }

    /** @return Collection<int, Collection<string, EmployeeDailyRecord>> */
    private function loadStoredRecords(): Collection
    {
        $storedByEmployee = $this->indexStoredRecords($this->employeeList->pluck('id')->all());

        return collect($storedByEmployee)->map(fn (array $records) => collect($records));
    }

    /** @return list<array{start: string, end: string, members: array<int, int>}> */
    private function findLockedPeriods(): array
    {
        return $this->lockedPeriods ??= PayPeriod::where('status', '!=', PayPeriod::STATUS_OPEN)
            ->whereDate('start_date', '<=', $this->dateTo->toDateString())
            ->whereDate('end_date', '>=', $this->dateFrom->toDateString())
            ->get()
            ->map(fn (PayPeriod $period) => [
                'start' => $period->start_date->toDateString(),
                'end' => $period->end_date->toDateString(),
                'members' => array_flip($period->findMemberEmployeeIds()),
            ])
            ->all();
    }
}
