<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListHrCatalogRequest;
use App\Http\Requests\ListProgramsRequest;
use App\Http\Requests\StoreHrDocumentTypeRequest;
use App\Http\Requests\UpdateHrDocumentTypeRequest;
use App\Http\Resources\HrDocumentTypeResource;
use App\Models\Employee;
use App\Models\HrDocumentType;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class HrDocumentTypeController extends Controller
{
    use SearchesPaginatedLists;

    public const USED_DELETE_MESSAGE = 'The document type is used on an employee document and cannot be deleted. Deactivate it instead.';

    private const SEARCH_COLUMNS = ['name'];

    public function listDocumentTypes(ListHrCatalogRequest $request): JsonResponse
    {
        $listQuery = HrDocumentType::query()
            ->withExists('documents')
            ->when($request->filled('status'), fn ($query) => $query->where('is_active', $request->validated('status') === ListProgramsRequest::STATUS_ACTIVE))
            ->orderBy('name')
            ->orderBy('id');
        $this->applySearch($listQuery, (string) $request->validated('search'));
        $typePage = $listQuery->paginate();

        return response()->json([
            'document_types' => HrDocumentTypeResource::collection($typePage->getCollection()),
            'meta' => $this->buildPageMeta($typePage),
        ]);
    }

    public function showDocumentType(int $id): JsonResponse
    {
        return response()->json(['document_type' => HrDocumentTypeResource::make(HrDocumentType::findOrFail($id))]);
    }

    public function createDocumentType(StoreHrDocumentTypeRequest $request): JsonResponse
    {
        $documentType = DB::transaction(fn () => $this->createWithinLock($request), Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['document_type' => HrDocumentTypeResource::make($documentType)], Response::HTTP_CREATED);
    }

    public function updateDocumentType(UpdateHrDocumentTypeRequest $request, int $id): JsonResponse
    {
        HrDocumentType::findOrFail($id);
        $documentType = DB::transaction(fn () => $this->updateWithinLock($request, $id), Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['document_type' => HrDocumentTypeResource::make($documentType)]);
    }

    public function deactivateDocumentType(int $id): JsonResponse
    {
        return $this->saveActiveState(HrDocumentType::findOrFail($id), false);
    }

    public function reactivateDocumentType(int $id): JsonResponse
    {
        return $this->saveActiveState(HrDocumentType::findOrFail($id), true);
    }

    public function deleteDocumentType(int $id): Response|JsonResponse
    {
        HrDocumentType::findOrFail($id);

        return DB::transaction(fn () => $this->deleteWithinLock($id), Employee::TRANSACTION_ATTEMPTS);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function createWithinLock(StoreHrDocumentTypeRequest $request): HrDocumentType
    {
        $this->rejectTakenName($request, null);

        return HrDocumentType::create($request->buildTypeAttributes());
    }

    private function updateWithinLock(UpdateHrDocumentTypeRequest $request, int $id): HrDocumentType
    {
        $documentType = HrDocumentType::lockForUpdate()->findOrFail($id);
        $this->rejectTakenName($request, $id);
        $documentType->update($request->buildTypeAttributes());

        return $documentType;
    }

    private function deleteWithinLock(int $id): Response|JsonResponse
    {
        // locked so a document upload for this type cannot slip in between the used check and the delete
        $documentType = HrDocumentType::lockForUpdate()->findOrFail($id);

        if ($documentType->isUsed()) {
            return response()->json(['message' => self::USED_DELETE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $documentType->delete();

        return response()->noContent();
    }

    private function rejectTakenName(StoreHrDocumentTypeRequest $request, ?int $ownId): void
    {
        $isNameTaken = HrDocumentType::withSameName($request->validated('name'))->when($ownId !== null, fn ($query) => $query->whereKeyNot($ownId))->lockForUpdate()->exists();

        if ($isNameTaken) {
            throw ValidationException::withMessages(['name' => StoreHrDocumentTypeRequest::NAME_TAKEN_MESSAGE]);
        }
    }

    private function saveActiveState(HrDocumentType $documentType, bool $isActive): JsonResponse
    {
        $documentType->forceFill(['is_active' => $isActive])->save();

        return response()->json(['document_type' => HrDocumentTypeResource::make($documentType)]);
    }
}
