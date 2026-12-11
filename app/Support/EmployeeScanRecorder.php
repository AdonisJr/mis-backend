<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployeeTimeLog;
use App\Models\StudentAttendance;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class EmployeeScanRecorder
{
    private const TRANSACTION_ATTEMPTS = 3;

    private const TIME_FORMAT = 'H:i:s';

    private readonly CarbonImmutable $scannedAt;

    public function __construct(private readonly Employee $employee)
    {
        // whole seconds, because the stored datetime carries none and the debounce compares against it
        $this->scannedAt = now()->toImmutable()->startOfSecond();
    }

    /** The logged tap, or null when it fell inside the debounce window and was ignored. */
    public function record(): ?EmployeeTimeLog
    {
        return DB::transaction(fn () => $this->recordWithinLock(), self::TRANSACTION_ATTEMPTS);
    }

    public function resolveDate(): string
    {
        return $this->scannedAt->toDateString();
    }

    public function resolveStatus(): string
    {
        $firstInTime = $this->findFirstInTime();

        if ($firstInTime === null || $this->isPayHoliday()) {
            return StudentAttendance::STATUS_PRESENT;
        }

        $schedule = $this->employee->findWorkScheduleAssignmentOn($this->scannedAt)?->workSchedule;
        $scheduleDay = $schedule?->load('days')->findDayFor($this->scannedAt);

        if ($scheduleDay === null || $scheduleDay->countLateMinutes($firstInTime, $schedule->grace_minutes) === 0) {
            return StudentAttendance::STATUS_PRESENT;
        }

        return StudentAttendance::STATUS_LATE;
    }

    private function recordWithinLock(): ?EmployeeTimeLog
    {
        // the employee row is the lock target, so two taps of one card serialise and the second one is debounced
        Employee::whereKey($this->employee->id)->lockForUpdate()->first();

        $lastLog = $this->findLatestLogOn($this->scannedAt);

        if ($lastLog !== null && $this->isWithinDebounce($lastLog)) {
            return null;
        }

        return $this->employee->timeLogs()->create([
            'date' => $this->scannedAt->toDateString(),
            'scanned_at' => $this->scannedAt,
            'direction' => $this->resolveDirection($lastLog),
        ]);
    }

    private function findLatestLogOn(CarbonImmutable $date): ?EmployeeTimeLog
    {
        return $this->employee->timeLogs()
            ->whereDate('date', $date->toDateString())
            ->orderByDesc('scanned_at')
            ->orderByDesc('id')
            ->first();
    }

    private function isWithinDebounce(EmployeeTimeLog $lastLog): bool
    {
        return $lastLog->scanned_at->diffInSeconds($this->scannedAt, true) < config('attendance.debounce_seconds');
    }

    private function resolveDirection(?EmployeeTimeLog $lastLog): string
    {
        if ($lastLog !== null) {
            return $lastLog->resolveOppositeDirection();
        }

        return $this->isCarryOverTap() ? EmployeeTimeLog::DIRECTION_OUT : EmployeeTimeLog::DIRECTION_IN;
    }

    // the first tap of a day, early in the morning, that follows a dangling `in` of the previous night is that night's `out`
    private function isCarryOverTap(): bool
    {
        if ($this->scannedAt->format(self::TIME_FORMAT) >= EmployeeTimeLog::CARRYOVER_CUTOFF.':00') {
            return false;
        }

        $previousLog = $this->findLatestLogOn($this->scannedAt->subDay());

        return $previousLog !== null && $previousLog->direction === EmployeeTimeLog::DIRECTION_IN;
    }

    private function findFirstInTime(): ?string
    {
        $firstInLog = $this->employee->timeLogs()
            ->whereDate('date', $this->scannedAt->toDateString())
            ->where('direction', EmployeeTimeLog::DIRECTION_IN)
            ->orderBy('scanned_at')
            ->orderBy('id')
            ->first();

        return $firstInLog?->scanned_at->format(self::TIME_FORMAT);
    }

    private function isPayHoliday(): bool
    {
        return app(HolidayCalendar::class)->isHoliday($this->scannedAt);
    }
}
