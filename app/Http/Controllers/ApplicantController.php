<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListApplicantsRequest;
use App\Http\Requests\SaveApplicantRequest;
use App\Http\Resources\ApplicantResource;
use App\Models\Applicant;
use App\Models\ApplicantAccessLog;
use App\Models\Employee;
use App\Support\HrFileStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ApplicantController extends Controller
{
    use SearchesPaginatedLists;

    private const SEARCH_COLUMNS = ['last_name', 'first_name', 'email'];

    private const RESUME_FIELD = 'resume';

    public function listApplicants(ListApplicantsRequest $request): JsonResponse
    {
        $listQuery = Applicant::whereNull('purged_at')
            ->when($request->filled('source'), fn ($query) => $query->where('source', $request->validated('source')))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id');
        $this->applySearch($listQuery, (string) $request->validated('search'));
        $applicantPage = $listQuery->paginate();

        return response()->json([
            'applicants' => ApplicantResource::collection($applicantPage->getCollection()),
            'meta' => $this->buildPageMeta($applicantPage),
        ]);
    }

    public function createApplicant(SaveApplicantRequest $request): JsonResponse
    {
        $applicant = Applicant::create($request->buildApplicantAttributes());

        if ($request->hasFile(self::RESUME_FIELD)) {
            $this->attachResume($request, $applicant);
        }

        return response()->json([
            'applicant' => ApplicantResource::make($applicant),
            'duplicate_warnings' => $applicant->listDuplicateWarnings(),
        ], Response::HTTP_CREATED);
    }

    public function showApplicant(int $id): JsonResponse
    {
        return response()->json(['applicant' => ApplicantResource::make(Applicant::findOrFail($id))]);
    }

    public function updateApplicant(SaveApplicantRequest $request, int $id): JsonResponse
    {
        $applicant = Applicant::findOrFail($id);
        $fileStore = new HrFileStore($applicant);
        $storedPath = $request->hasFile(self::RESUME_FIELD) ? $fileStore->storeFile($request->file(self::RESUME_FIELD)) : null;
        $fileAttributes = $storedPath === null ? [] : $fileStore->buildFileAttributes($request->file(self::RESUME_FIELD), $storedPath);

        try {
            [$applicant, $stalePath] = DB::transaction(fn () => $this->updateWithinLock($request, $id, $fileAttributes), Employee::TRANSACTION_ATTEMPTS);
        } catch (Throwable $failure) {
            $fileStore->deleteFile($storedPath);

            throw $failure;
        }

        // the old file goes only after the commit, so a failed update never loses it
        $fileStore->deleteFile($stalePath);

        return response()->json([
            'applicant' => ApplicantResource::make($applicant),
            'duplicate_warnings' => $applicant->listDuplicateWarnings(),
        ]);
    }

    public function deleteApplicant(int $id): Response
    {
        $applicant = Applicant::findOrFail($id);
        $stalePath = DB::transaction(function () use ($id) {
            $lockedApplicant = Applicant::lockForUpdate()->findOrFail($id);

            if ($lockedApplicant->applications()->exists()) {
                throw ValidationException::withMessages(['applicant' => Applicant::HAS_APPLICATIONS_MESSAGE]);
            }

            $lockedApplicant->delete();

            return $lockedApplicant->file_path;
        }, Employee::TRANSACTION_ATTEMPTS);
        (new HrFileStore($applicant))->deleteFile($stalePath);

        return response()->noContent();
    }

    public function downloadResume(Request $request, int $id): Response
    {
        $applicant = Applicant::findOrFail($id);
        $downloadResponse = (new HrFileStore($applicant))->buildDownloadResponse($applicant);

        if (! $downloadResponse instanceof JsonResponse) {
            ApplicantAccessLog::create([
                'applicant_id' => $applicant->id,
                'actor_user_id' => $request->user()->id,
                'action' => ApplicantAccessLog::ACTION_RESUME_DOWNLOAD,
                'ip_address' => $request->ip(),
            ]);
        }

        return $downloadResponse;
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    // the row exists first; a failed file write removes it again, so a new applicant never keeps a half-saved resume
    private function attachResume(SaveApplicantRequest $request, Applicant $applicant): void
    {
        $fileStore = new HrFileStore($applicant);
        $storedPath = null;

        try {
            $storedPath = $fileStore->storeFile($request->file(self::RESUME_FIELD));
            $applicant->forceFill($fileStore->buildFileAttributes($request->file(self::RESUME_FIELD), $storedPath))->save();
        } catch (Throwable $failure) {
            $fileStore->deleteFile($storedPath);
            $applicant->delete();

            throw $failure;
        }
    }

    /**
     * @param  array<string, mixed>  $fileAttributes
     * @return array{0: Applicant, 1: string|null} the saved applicant and the replaced file path
     */
    private function updateWithinLock(SaveApplicantRequest $request, int $id, array $fileAttributes): array
    {
        $applicant = Applicant::lockForUpdate()->findOrFail($id);

        if ($applicant->isPurged()) {
            throw ValidationException::withMessages(['applicant' => Applicant::PURGED_MESSAGE]);
        }

        $stalePath = $fileAttributes === [] ? null : $applicant->file_path;
        $applicant->fill($request->buildApplicantAttributes())->forceFill($fileAttributes)->save();

        return [$applicant, $stalePath];
    }
}
