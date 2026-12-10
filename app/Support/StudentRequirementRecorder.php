<?php

namespace App\Support;

use App\Models\RequirementType;
use App\Models\Student;
use App\Models\StudentRequirement;
use App\Models\StudentRequirementEvent;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Writes one checklist item and its history. Lock order is student, requirement type, then the record.
 * A write on an item that does not apply returns null and changes nothing.
 */
class StudentRequirementRecorder
{
    public const FILE_DIRECTORY = 'requirements';

    public const FILE_DISK = 'local';

    public const FILE_SAVE_FAILED_MESSAGE = 'The file could not be saved. Try again.';

    private const FILE_NAME_MAX_LENGTH = 255;

    private ?string $staleFilePath = null;

    public function __construct(
        private readonly Student $student,
        private readonly RequirementType $requirementType,
        private readonly User $actor,
    ) {}

    /**
     * @param  array<string, mixed>  $validatedItem
     */
    public function saveItem(array $validatedItem): ?StudentRequirement
    {
        return DB::transaction(fn () => $this->saveItemWithinLock($validatedItem), RequirementType::TRANSACTION_ATTEMPTS);
    }

    public function replaceFile(UploadedFile $uploadedFile): ?StudentRequirement
    {
        $storedPath = $this->storeUploadedFile($uploadedFile);

        try {
            $record = DB::transaction(fn () => $this->attachFileWithinLock($uploadedFile, $storedPath), RequirementType::TRANSACTION_ATTEMPTS);
        } catch (Throwable $failure) {
            Storage::disk(self::FILE_DISK)->delete($storedPath);

            throw $failure;
        }

        // an item that no longer applies keeps its old file; only the upload that was refused is dropped
        $this->deleteStoredFile($record === null ? $storedPath : $this->staleFilePath);

        return $record;
    }

    public function removeFile(): ?StudentRequirement
    {
        $record = DB::transaction(fn () => $this->detachFileWithinLock(), RequirementType::TRANSACTION_ATTEMPTS);
        $this->deleteStoredFile($this->staleFilePath);

        return $record;
    }

    /**
     * @param  array<string, mixed>  $validatedItem
     */
    private function saveItemWithinLock(array $validatedItem): ?StudentRequirement
    {
        $record = $this->lockApplicableRecord();

        if ($record === null) {
            return null;
        }

        $oldStatus = $record->status;
        $newStatus = $validatedItem['status'];
        $newValues = $this->buildNewValues($newStatus, $validatedItem);
        $changedFields = $this->listChangedFields($record, $newValues);

        if ($changedFields === [] && $oldStatus === $newStatus) {
            return $record;
        }

        $record->fill($newValues)->forceFill([
            'status' => $newStatus,
            'received_by_user_id' => $this->resolveReceiverId($record, $newStatus),
        ])->save();
        $this->logEvent($record, $oldStatus, $changedFields);

        return $record;
    }

    private function attachFileWithinLock(UploadedFile $uploadedFile, string $storedPath): ?StudentRequirement
    {
        $this->staleFilePath = null;
        $record = $this->lockApplicableRecord();

        if ($record === null) {
            return null;
        }

        $this->staleFilePath = $record->file_path;
        $record->forceFill([
            'file_path' => $storedPath,
            'file_name' => mb_substr($uploadedFile->getClientOriginalName(), 0, self::FILE_NAME_MAX_LENGTH),
            'file_mime' => $uploadedFile->getMimeType() ?? $uploadedFile->getClientMimeType(),
            'file_size' => $uploadedFile->getSize(),
            'file_uploaded_at' => now(),
        ])->save();
        $this->logEvent($record, $record->status, [StudentRequirementEvent::FIELD_FILE]);

        return $record;
    }

    private function detachFileWithinLock(): ?StudentRequirement
    {
        $this->staleFilePath = null;
        Student::lockForUpdate()->findOrFail($this->student->id);
        $record = $this->findLockedRecord();

        if ($record === null || $record->file_path === null) {
            return null;
        }

        $this->staleFilePath = $record->file_path;
        $record->forceFill(['file_path' => null, 'file_name' => null, 'file_mime' => null, 'file_size' => null, 'file_uploaded_at' => null])->save();
        $this->logEvent($record, $record->status, [StudentRequirementEvent::FIELD_FILE]);

        return $record;
    }

    private function lockApplicableRecord(): ?StudentRequirement
    {
        $lockedStudent = Student::lockForUpdate()->findOrFail($this->student->id);
        $lockedType = RequirementType::lockForUpdate()->with('gradeLevels')->findOrFail($this->requirementType->id);

        // checked under the locks, so a type deactivated or a student moved a moment ago is refused here and not only in the controller
        if (! (new ApplicableRequirementFinder(collect([$lockedStudent])))->isApplicable($lockedStudent, $lockedType)) {
            return null;
        }

        return $this->findLockedRecord() ?? (new StudentRequirement)->forceFill([
            'student_id' => $this->student->id,
            'requirement_type_id' => $this->requirementType->id,
        ]);
    }

    private function findLockedRecord(): ?StudentRequirement
    {
        return StudentRequirement::lockForUpdate()
            ->where('student_id', $this->student->id)
            ->where('requirement_type_id', $this->requirementType->id)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $validatedItem
     * @return array<string, mixed>
     */
    private function buildNewValues(string $newStatus, array $validatedItem): array
    {
        $isSubmitted = $newStatus === StudentRequirement::STATUS_SUBMITTED;

        return [
            StudentRequirementEvent::FIELD_DATE_SUBMITTED => $isSubmitted ? $validatedItem['date_submitted'] : null,
            StudentRequirementEvent::FIELD_REMARKS => $validatedItem['remarks'] ?? null,
            StudentRequirementEvent::FIELD_IS_ORIGINAL => (bool) $validatedItem['is_original'],
        ];
    }

    /**
     * @param  array<string, mixed>  $newValues
     * @return list<string>
     */
    private function listChangedFields(StudentRequirement $record, array $newValues): array
    {
        $oldValues = [
            StudentRequirementEvent::FIELD_DATE_SUBMITTED => $record->date_submitted?->toDateString(),
            StudentRequirementEvent::FIELD_REMARKS => $record->remarks,
            StudentRequirementEvent::FIELD_IS_ORIGINAL => $record->is_original,
        ];

        return array_keys(array_filter($newValues, fn (mixed $newValue, string $field) => $newValue !== $oldValues[$field], ARRAY_FILTER_USE_BOTH));
    }

    private function resolveReceiverId(StudentRequirement $record, string $newStatus): ?int
    {
        if ($newStatus !== StudentRequirement::STATUS_SUBMITTED) {
            return null;
        }

        // kept while the item stays submitted, so a later edit by someone else does not take the credit
        $isAlreadySubmitted = $record->status === StudentRequirement::STATUS_SUBMITTED && $record->received_by_user_id !== null;

        return $isAlreadySubmitted ? $record->received_by_user_id : $this->actor->id;
    }

    /**
     * @param  list<string>  $changedFields
     */
    private function logEvent(StudentRequirement $record, string $oldStatus, array $changedFields): void
    {
        $record->events()->make([
            'old_status' => $oldStatus,
            'new_status' => $record->status,
            'changed_fields' => $changedFields,
        ])->forceFill(['user_id' => $this->actor->id])->save();
    }

    private function storeUploadedFile(UploadedFile $uploadedFile): string
    {
        $storedPath = $uploadedFile->store(self::FILE_DIRECTORY.'/'.$this->student->id, self::FILE_DISK);

        // the local disk does not throw: a failed write comes back as false
        if (! is_string($storedPath) || $storedPath === '') {
            throw ValidationException::withMessages(['file' => self::FILE_SAVE_FAILED_MESSAGE]);
        }

        return $storedPath;
    }

    private function deleteStoredFile(?string $storedPath): void
    {
        if ($storedPath === null) {
            return;
        }

        Storage::disk(self::FILE_DISK)->delete($storedPath);
    }
}
