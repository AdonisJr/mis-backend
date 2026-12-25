<?php

namespace App\Support;

use App\Models\Applicant;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\EmploymentContract;
use App\Models\PayrollPayslip;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/** Reads and writes HR files on the configured HR disk; the path never leaves the server. */
class HrFileStore
{
    public const NO_FILE_MESSAGE = 'No file is attached to this record.';

    public const FILE_SAVE_FAILED_MESSAGE = 'The file could not be saved. Try again.';

    private const APPLICANT_DIRECTORY = 'applicants';

    private const COPY_NAME_LENGTH = 40;

    private const FILE_NAME_MAX_LENGTH = 255;

    private const DISPOSITION_HEADER = 'Content-Disposition';

    private const CONTROL_CHARACTERS = '/[\x00-\x1F\x7F]/';

    public function __construct(private readonly Employee|Applicant $owner) {}

    public function storeFile(UploadedFile $uploadedFile): string
    {
        $storedPath = $uploadedFile->store($this->buildOwnerDirectory(), config('hr.disk'));

        // the local disk does not throw: a failed write comes back as false
        if (! is_string($storedPath) || $storedPath === '') {
            throw ValidationException::withMessages(['file' => self::FILE_SAVE_FAILED_MESSAGE]);
        }

        return $storedPath;
    }

    /**
     * @return array{file_path: string, file_name: string, file_mime: string, file_size: int}
     */
    public function buildFileAttributes(UploadedFile $uploadedFile, string $storedPath): array
    {
        return [
            'file_path' => $storedPath,
            'file_name' => mb_substr($uploadedFile->getClientOriginalName(), 0, self::FILE_NAME_MAX_LENGTH),
            'file_mime' => $uploadedFile->getMimeType() ?? $uploadedFile->getClientMimeType(),
            'file_size' => $uploadedFile->getSize(),
        ];
    }

    /**
     * Copies the applicant resume into this employee's folder; the applicant keeps its own file.
     *
     * @return array{file_path: string, file_name: string, file_mime: string, file_size: int}
     */
    public function copyApplicantFile(Applicant $applicant): array
    {
        $copiedPath = $this->buildOwnerDirectory().'/'.Str::random(self::COPY_NAME_LENGTH).'.'.pathinfo($applicant->file_path, PATHINFO_EXTENSION);

        // the local disk does not throw: a failed copy comes back as false
        if (! Storage::disk(config('hr.disk'))->copy($applicant->file_path, $copiedPath)) {
            throw ValidationException::withMessages(['file' => self::FILE_SAVE_FAILED_MESSAGE]);
        }

        return [
            'file_path' => $copiedPath,
            'file_name' => $applicant->file_name,
            'file_mime' => $applicant->file_mime,
            'file_size' => $applicant->file_size,
        ];
    }

    public function deleteFile(?string $path): void
    {
        if ($path === null) {
            return;
        }

        Storage::disk(config('hr.disk'))->delete($path);
    }

    public function buildDownloadResponse(EmployeeDocument|EmploymentContract|PayrollPayslip|Applicant $fileRecord): Response|JsonResponse
    {
        $fileDisk = Storage::disk(config('hr.disk'));

        if ($fileRecord->file_path === null || ! $fileDisk->exists($fileRecord->file_path)) {
            return response()->json(['message' => self::NO_FILE_MESSAGE], Response::HTTP_NOT_FOUND);
        }

        return $fileDisk->response($fileRecord->file_path, $fileRecord->file_name, [
            'Content-Type' => $fileRecord->file_mime,
            self::DISPOSITION_HEADER => $this->buildDispositionHeader($fileRecord->file_name),
        ]);
    }

    private function buildOwnerDirectory(): string
    {
        if ($this->owner instanceof Applicant) {
            return config('hr.directory').'/'.self::APPLICANT_DIRECTORY.'/'.$this->owner->id;
        }

        return config('hr.directory').'/'.$this->owner->id;
    }

    private function buildDispositionHeader(string $fileName): string
    {
        $safeName = addcslashes(preg_replace(self::CONTROL_CHARACTERS, '', $fileName), '"\\');

        return 'inline; filename="'.$safeName.'"';
    }
}
