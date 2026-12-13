<?php

namespace App\Support;

use App\Http\Requests\UpdateEmployeeRfidRequest;
use App\Http\Requests\UpdateStudentRfidRequest;
use App\Models\Employee;
use App\Models\Student;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RfidCardRegistry
{
    public const LOCK_SERIES = 'rfid_assignment';

    private const TRANSACTION_ATTEMPTS = 3;

    public function __construct(private readonly string $rfid) {}

    /** The refusal text when the card belongs to a student or employee other than the owner; null when the owner may take it. */
    public function findTakenMessage(string $ownerClass, int $ownerId): ?string
    {
        $cardStudent = Student::where('rfid', $this->rfid)
            ->when($ownerClass === Student::class, fn ($query) => $query->whereKeyNot($ownerId))
            ->first();

        if ($cardStudent !== null) {
            return UpdateStudentRfidRequest::buildCardTakenMessage($cardStudent);
        }

        $cardEmployee = Employee::where('rfid', $this->rfid)
            ->when($ownerClass === Employee::class, fn ($query) => $query->whereKeyNot($ownerId))
            ->first();

        return $cardEmployee === null ? null : UpdateEmployeeRfidRequest::buildCardTakenMessage($cardEmployee);
    }

    public function assignTo(Student|Employee $cardOwner): void
    {
        DB::transaction(fn () => $this->assignWithinLock($cardOwner), self::TRANSACTION_ATTEMPTS);
    }

    private function assignWithinLock(Student|Employee $cardOwner): void
    {
        $this->lockAssignments();
        $this->rejectTakenCard($cardOwner);

        try {
            $cardOwner->forceFill(['rfid' => $this->rfid])->save();
        } catch (UniqueConstraintViolationException $exception) {
            // the unique index of either table is the final guard if a write bypassed the mutex
            $takenMessage = $this->findTakenMessage($cardOwner::class, $cardOwner->id);

            if ($takenMessage === null) {
                throw $exception;
            }

            throw ValidationException::withMessages(['rfid' => $takenMessage]);
        }
    }

    // one mutex row serialises every student and employee assignment; it is never incremented
    private function lockAssignments(): void
    {
        $now = now();
        DB::table('receipt_counters')->insertOrIgnore(['series' => self::LOCK_SERIES, 'last_number' => 0, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('receipt_counters')->where('series', self::LOCK_SERIES)->lockForUpdate()->first();
    }

    private function rejectTakenCard(Student|Employee $cardOwner): void
    {
        $takenMessage = $this->findTakenMessage($cardOwner::class, $cardOwner->id);

        if ($takenMessage !== null) {
            throw ValidationException::withMessages(['rfid' => $takenMessage]);
        }
    }
}
