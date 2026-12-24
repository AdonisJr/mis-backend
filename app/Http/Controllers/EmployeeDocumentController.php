<?php

namespace App\Http\Controllers;

use App\Http\Requests\SelfServiceRequest;
use App\Http\Requests\StoreEmployeeDocumentRequest;
use App\Http\Requests\UpdateEmployeeDocumentRequest;
use App\Http\Resources\EmployeeDocumentResource;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\EmployeeDocument;
use App\Support\EmployeeAuditTrail;
use App\Support\HrFileStore;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class EmployeeDocumentController extends Controller
{
    private const RELATIONS = ['documentType'];

    private const AUDIT_FIELDS = ['documents'];

    public function listDocuments(int $id): JsonResponse
    {
        $documents = Employee::findOrFail($id)->documents()->with(self::RELATIONS)->orderByDesc('created_at')->orderByDesc('id')->get();

        return response()->json(['documents' => EmployeeDocumentResource::collection($documents)]);
    }

    public function uploadDocument(StoreEmployeeDocumentRequest $request, int $id): JsonResponse
    {
        $employee = Employee::findOrFail($id);
        $fileStore = new HrFileStore($employee);
        $storedPath = $fileStore->storeFile($request->file('file'));

        try {
            $document = DB::transaction(fn () => $this->createWithinTransaction($request, $employee, $fileStore->buildFileAttributes($request->file('file'), $storedPath)), Employee::TRANSACTION_ATTEMPTS);
        } catch (Throwable $failure) {
            $fileStore->deleteFile($storedPath);

            throw $failure;
        }

        return response()->json(['document' => EmployeeDocumentResource::make($document->load(self::RELATIONS))], Response::HTTP_CREATED);
    }

    public function updateDocument(UpdateEmployeeDocumentRequest $request, int $id): JsonResponse
    {
        $document = EmployeeDocument::findOrFail($id);
        $fileStore = new HrFileStore($document->employee);
        $storedPath = $request->hasFile('file') ? $fileStore->storeFile($request->file('file')) : null;
        $fileAttributes = $storedPath === null ? [] : $fileStore->buildFileAttributes($request->file('file'), $storedPath);

        try {
            [$document, $stalePath] = DB::transaction(fn () => $this->updateWithinLock($request, $id, $fileAttributes), Employee::TRANSACTION_ATTEMPTS);
        } catch (Throwable $failure) {
            $fileStore->deleteFile($storedPath);

            throw $failure;
        }

        // the old file goes only after the commit, so a failed update never loses it
        $fileStore->deleteFile($stalePath);

        return response()->json(['document' => EmployeeDocumentResource::make($document->load(self::RELATIONS))]);
    }

    public function deleteDocument(Request $request, int $id): Response
    {
        $document = EmployeeDocument::findOrFail($id);
        DB::transaction(function () use ($request, $document) {
            $document->delete();
            (new EmployeeAuditTrail($request, $document->employee))->record(EmployeeAuditLog::ACTION_UPDATE, self::AUDIT_FIELDS);
        }, Employee::TRANSACTION_ATTEMPTS);
        (new HrFileStore($document->employee))->deleteFile($document->file_path);

        return response()->noContent();
    }

    public function listOwnDocuments(SelfServiceRequest $request): JsonResponse
    {
        $documents = $this->buildVisibleDocumentQuery($request)->with(self::RELATIONS)->orderByDesc('created_at')->orderByDesc('id')->get();

        return response()->json(['documents' => EmployeeDocumentResource::collection($documents)]);
    }

    public function downloadOwnDocument(SelfServiceRequest $request, int $id): Response
    {
        return $this->buildAuditedDownload($request, $this->buildVisibleDocumentQuery($request)->findOrFail($id));
    }

    public function downloadDocument(Request $request, int $id): Response
    {
        return $this->buildAuditedDownload($request, EmployeeDocument::findOrFail($id));
    }

    /** @return HasMany<EmployeeDocument, Employee> the caller's documents of the types HR has made visible to employees */
    private function buildVisibleDocumentQuery(SelfServiceRequest $request): HasMany
    {
        return $request->findOwnEmployee()->documents()->whereHas('documentType', fn ($typeQuery) => $typeQuery->where('is_employee_visible', true));
    }

    private function buildAuditedDownload(Request $request, EmployeeDocument $document): Response
    {
        $downloadResponse = (new HrFileStore($document->employee))->buildDownloadResponse($document);

        if (! $downloadResponse instanceof JsonResponse) {
            (new EmployeeAuditTrail($request, $document->employee))->record(EmployeeAuditLog::ACTION_DOCUMENT_DOWNLOAD, ['employee_document:'.$document->id]);
        }

        return $downloadResponse;
    }

    /**
     * @param  array<string, mixed>  $fileAttributes
     */
    private function createWithinTransaction(StoreEmployeeDocumentRequest $request, Employee $employee, array $fileAttributes): EmployeeDocument
    {
        $document = $employee->documents()->create([
            ...$request->buildDocumentAttributes(),
            ...$fileAttributes,
            'uploaded_by_user_id' => $request->user()->id,
        ]);
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_UPDATE, self::AUDIT_FIELDS);

        return $document;
    }

    /**
     * @param  array<string, mixed>  $fileAttributes
     * @return array{0: EmployeeDocument, 1: string|null} the saved document and the replaced file path
     */
    private function updateWithinLock(UpdateEmployeeDocumentRequest $request, int $id, array $fileAttributes): array
    {
        $document = EmployeeDocument::lockForUpdate()->findOrFail($id);
        $stalePath = $fileAttributes === [] ? null : $document->file_path;
        $document->forceFill([...$request->buildDocumentAttributes(), ...$fileAttributes])->save();
        (new EmployeeAuditTrail($request, $document->employee))->record(EmployeeAuditLog::ACTION_UPDATE, self::AUDIT_FIELDS);

        return [$document, $stalePath];
    }
}
