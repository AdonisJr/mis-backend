<?php

namespace App\Support;

use App\Models\AttendanceScan;
use App\Models\SchoolYear;
use App\Models\Student;
use App\Models\StudentAttendance;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AttendanceScanRecorder
{
    private const TRANSACTION_ATTEMPTS = 3;

    private const DEFAULT_LATE_AFTER = '07:30';

    // `H` takes 07:30 and `G` takes 7:30; Carbon's round-trip check accepts only one of them per format
    private const CUTOFF_INPUT_FORMATS = ['!H:i', '!G:i'];

    private const TIME_FORMAT = 'H:i:s';

    private readonly CarbonImmutable $scannedAt;

    private ?AttendanceScan $recordedScan = null;

    public function __construct(private readonly Student $student, private readonly SchoolYear $schoolYear)
    {
        // whole seconds, because the stored time columns carry none and the debounce compares against them
        $this->scannedAt = now()->toImmutable()->startOfSecond();
    }

    public function record(): StudentAttendance
    {
        return DB::transaction(fn () => $this->recordWithinLock(), self::TRANSACTION_ATTEMPTS);
    }

    public function findRecordedScan(): ?AttendanceScan
    {
        return $this->recordedScan;
    }

    private function recordWithinLock(): StudentAttendance
    {
        // a retried transaction must not keep the scan of the rolled-back attempt
        $this->recordedScan = null;

        // the student row is the lock target, so two first taps of one card serialise and the second one is debounced
        Student::whereKey($this->student->id)->lockForUpdate()->first();

        $attendance = $this->student->attendances()->whereDate('date', $this->scannedAt->toDateString())->first();

        if (! $attendance) {
            $attendance = $this->createTimeIn();
            $this->logScan($attendance, AttendanceScan::DIRECTION_IN);

            return $attendance;
        }

        $lastScan = $attendance->scans()->orderByDesc('scanned_at')->orderByDesc('id')->first();

        if ($this->isWithinDebounce($attendance, $lastScan)) {
            return $attendance;
        }

        $direction = $this->resolveNextDirection($attendance, $lastScan);

        if ($direction === AttendanceScan::DIRECTION_OUT) {
            $attendance->update(['time_out' => $this->scannedAt->format(self::TIME_FORMAT)]);
        }

        $this->logScan($attendance, $direction);

        return $attendance;
    }

    private function createTimeIn(): StudentAttendance
    {
        $attendance = new StudentAttendance([
            'student_id' => $this->student->id,
            'school_year_id' => $this->schoolYear->id,
            'date' => $this->scannedAt->toDateString(),
            'time_in' => $this->scannedAt->format(self::TIME_FORMAT),
        ]);
        $attendance->forceFill(['status' => $this->resolveStatus()])->save();

        return $attendance;
    }

    private function isWithinDebounce(StudentAttendance $attendance, ?AttendanceScan $lastScan): bool
    {
        $lastScanTime = $this->resolveLastScanTime($attendance, $lastScan);

        return $lastScanTime->diffInSeconds($this->scannedAt, true) < config('attendance.debounce_seconds');
    }

    private function resolveLastScanTime(StudentAttendance $attendance, ?AttendanceScan $lastScan): CarbonImmutable
    {
        if ($lastScan) {
            return $lastScan->scanned_at->toImmutable();
        }

        return CarbonImmutable::parse($attendance->date->toDateString().' '.($attendance->time_out ?? $attendance->time_in));
    }

    private function resolveNextDirection(StudentAttendance $attendance, ?AttendanceScan $lastScan): string
    {
        if ($lastScan) {
            return $lastScan->resolveOppositeDirection();
        }

        // a day recorded before the scan log existed continues from its summary row
        return $attendance->time_out === null ? AttendanceScan::DIRECTION_OUT : AttendanceScan::DIRECTION_IN;
    }

    private function logScan(StudentAttendance $attendance, string $direction): void
    {
        $this->recordedScan = $attendance->scans()->create([
            'student_id' => $attendance->student_id,
            'school_year_id' => $attendance->school_year_id,
            'date' => $attendance->date->toDateString(),
            'scanned_at' => $this->scannedAt,
            'direction' => $direction,
        ]);
    }

    private function resolveStatus(): string
    {
        $lateAfter = $this->parseLateCutoff()->format(self::TIME_FORMAT);

        return $this->scannedAt->format(self::TIME_FORMAT) > $lateAfter
            ? StudentAttendance::STATUS_LATE
            : StudentAttendance::STATUS_PRESENT;
    }

    private function parseLateCutoff(): CarbonImmutable
    {
        $configured = (string) config('attendance.late_after');

        foreach (self::CUTOFF_INPUT_FORMATS as $inputFormat) {
            if (CarbonImmutable::canBeCreatedFromFormat($configured, $inputFormat)) {
                return CarbonImmutable::createFromFormat($inputFormat, $configured);
            }
        }

        return CarbonImmutable::createFromFormat(self::CUTOFF_INPUT_FORMATS[0], self::DEFAULT_LATE_AFTER);
    }
}
