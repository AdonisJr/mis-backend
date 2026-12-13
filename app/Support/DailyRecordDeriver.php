<?php

namespace App\Support;

use App\Models\EmployeeDailyRecord;
use App\Models\EmployeeTimeLog;
use App\Models\EmployeeWorkSchedule;
use App\Models\LeaveRequest;
use App\Models\TimeCorrection;
use App\Models\WorkScheduleDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Derives one employee's record for one date from taps, the approved correction, approved overtime and approved paid leave. */
class DailyRecordDeriver
{
    private const TIME_FORMAT = 'H:i:s';

    private ?WorkScheduleDay $scheduleDay;

    private ?string $firstIn = null;

    private ?string $lastOut = null;

    /**
     * @param  Collection<int, EmployeeTimeLog>  $logs  the date's taps, oldest first
     */
    public function __construct(
        private readonly CarbonImmutable $date,
        private readonly EmployeeWorkSchedule $assignment,
        private readonly bool $isPayHoliday,
        private readonly Collection $logs,
        private readonly bool $hasNextDayCarryOver,
        private readonly ?TimeCorrection $correction,
        private readonly int $approvedOvertimeMinutes,
        private readonly bool $isToday,
        private readonly ?LeaveRequest $paidLeave,
    ) {
        $this->scheduleDay = $this->assignment->workSchedule->findDayFor($this->date);
    }

    /** @return array<string, mixed> one value per EmployeeDailyRecord::DERIVED_ATTRIBUTES key */
    public function derive(): array
    {
        $this->resolveTimes();
        $status = $this->resolveStatus();
        $isOnLeave = $status === EmployeeDailyRecord::STATUS_ON_LEAVE;
        $isMissingOut = ! $isOnLeave && ! $this->isToday && $this->firstIn !== null && $this->lastOut === null;
        $isWorkdayPresent = $status === EmployeeDailyRecord::STATUS_PRESENT;

        return [
            'status' => $status,
            'first_in' => $this->firstIn,
            'last_out' => $this->lastOut,
            'scheduled_start' => $this->scheduleDay?->start_time,
            'scheduled_end' => $this->scheduleDay?->end_time,
            'late_minutes' => $isWorkdayPresent && ! $this->isHalfDayLeave(LeaveRequest::PORTION_AM) ? $this->countLateMinutes() : 0,
            'undertime_minutes' => $isWorkdayPresent && ! $this->isHalfDayLeave(LeaveRequest::PORTION_PM) ? $this->countUndertimeMinutes() : 0,
            'overtime_minutes' => min($this->approvedOvertimeMinutes, $this->countActualOvertime($status)),
            'is_missing_out' => $isMissingOut,
            'is_early_in' => $isWorkdayPresent && $this->firstIn < $this->scheduleDay->start_time,
            'is_cross_midnight' => $isMissingOut && $this->hasNextDayCarryOver,
            'is_corrected' => $this->correction !== null,
            'is_half_day_leave' => $this->isHalfDayLeave() && in_array($status, [EmployeeDailyRecord::STATUS_PRESENT, EmployeeDailyRecord::STATUS_ABSENT], true),
        ];
    }

    private function resolveTimes(): void
    {
        $firstInLog = $this->logs->first(fn (EmployeeTimeLog $log) => $log->direction === EmployeeTimeLog::DIRECTION_IN);
        $tapFirstIn = $firstInLog?->scanned_at->format(self::TIME_FORMAT);

        // a leading carry-over `out` belongs to the previous date, so only outs after the first in count
        $lastOutLog = $this->logs->last(fn (EmployeeTimeLog $log) => $log->direction === EmployeeTimeLog::DIRECTION_OUT && $this->isAfterFirstIn($log, $firstInLog));
        $tapLastOut = $lastOutLog?->scanned_at->format(self::TIME_FORMAT);

        $this->firstIn = $this->correction?->time_in ?? $tapFirstIn;
        $this->lastOut = $this->correction?->time_out ?? $tapLastOut;
    }

    private function isAfterFirstIn(EmployeeTimeLog $log, ?EmployeeTimeLog $firstInLog): bool
    {
        return $firstInLog !== null && $log->scanned_at->greaterThan($firstInLog->scanned_at);
    }

    private function resolveStatus(): string
    {
        if ($this->isPayHoliday) {
            return EmployeeDailyRecord::STATUS_HOLIDAY;
        }

        if ($this->scheduleDay === null) {
            return EmployeeDailyRecord::STATUS_REST_DAY;
        }

        if ($this->paidLeave !== null && $this->paidLeave->half_day_portion === null) {
            return EmployeeDailyRecord::STATUS_ON_LEAVE;
        }

        return $this->firstIn === null ? EmployeeDailyRecord::STATUS_ABSENT : EmployeeDailyRecord::STATUS_PRESENT;
    }

    // a null portion asks whether the date is any half-day leave
    private function isHalfDayLeave(?string $portion = null): bool
    {
        $leavePortion = $this->paidLeave?->half_day_portion;

        return $leavePortion !== null && ($portion === null || $leavePortion === $portion);
    }

    private function countLateMinutes(): int
    {
        return $this->scheduleDay->countLateMinutes($this->firstIn, $this->assignment->workSchedule->grace_minutes);
    }

    private function countUndertimeMinutes(): int
    {
        return $this->lastOut === null ? 0 : $this->scheduleDay->countUndertimeMinutes($this->lastOut);
    }

    private function countActualOvertime(string $status): int
    {
        if ($this->firstIn === null || $this->lastOut === null) {
            return 0;
        }

        if ($status === EmployeeDailyRecord::STATUS_PRESENT) {
            return $this->scheduleDay->countOvertimeMinutes($this->lastOut);
        }

        // a rest day or holiday has no scheduled end, so the whole worked span is overtime
        $isUnscheduledDay = in_array($status, [EmployeeDailyRecord::STATUS_REST_DAY, EmployeeDailyRecord::STATUS_HOLIDAY], true);

        return $isUnscheduledDay ? WorkScheduleDay::countWholeMinutes($this->firstIn, $this->lastOut) : 0;
    }
}
