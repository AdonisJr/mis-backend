<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListProgramsRequest;
use App\Http\Requests\ListRequirementTypesRequest;
use App\Http\Requests\StoreRequirementTypeRequest;
use App\Http\Requests\UpdateRequirementTypeRequest;
use App\Http\Resources\RequirementTypeResource;
use App\Models\RequirementType;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class RequirementTypeController extends Controller
{
    use SearchesPaginatedLists;

    public const USED_DELETE_MESSAGE = 'The requirement type is used on a student and cannot be deleted. Deactivate it instead.';

    private const SEARCH_COLUMNS = ['name', 'code'];

    private const RELATIONS = ['gradeLevels'];

    public function listRequirementTypes(ListRequirementTypesRequest $request): JsonResponse
    {
        $listQuery = RequirementType::with(self::RELATIONS)
            ->withExists('studentRequirements')
            ->when($request->filled('status'), fn ($query) => $query->where('is_active', $request->validated('status') === ListProgramsRequest::STATUS_ACTIVE))
            ->ordered();
        $this->applySearch($listQuery, (string) $request->validated('search'));
        $typePage = $listQuery->paginate();

        return response()->json([
            'requirement_types' => RequirementTypeResource::collection($typePage->getCollection()),
            'meta' => $this->buildPageMeta($typePage),
        ]);
    }

    public function showRequirementType(int $id): JsonResponse
    {
        return response()->json(['requirement_type' => RequirementTypeResource::make(RequirementType::with(self::RELATIONS)->findOrFail($id))]);
    }

    public function createRequirementType(StoreRequirementTypeRequest $request): JsonResponse
    {
        $requirementType = DB::transaction(fn () => $this->createWithinLock($request), RequirementType::TRANSACTION_ATTEMPTS);

        return response()->json(['requirement_type' => RequirementTypeResource::make($requirementType->load(self::RELATIONS))], Response::HTTP_CREATED);
    }

    public function updateRequirementType(UpdateRequirementTypeRequest $request, int $id): JsonResponse
    {
        RequirementType::findOrFail($id);
        $requirementType = DB::transaction(fn () => $this->updateWithinLock($request, $id), RequirementType::TRANSACTION_ATTEMPTS);

        return response()->json(['requirement_type' => RequirementTypeResource::make($requirementType->load(self::RELATIONS))]);
    }

    public function deactivateRequirementType(int $id): JsonResponse
    {
        return $this->saveActiveState(RequirementType::findOrFail($id), false);
    }

    public function reactivateRequirementType(int $id): JsonResponse
    {
        return $this->saveActiveState(RequirementType::findOrFail($id), true);
    }

    public function deleteRequirementType(int $id): Response|JsonResponse
    {
        RequirementType::findOrFail($id);

        return DB::transaction(fn () => $this->deleteWithinLock($id), RequirementType::TRANSACTION_ATTEMPTS);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function createWithinLock(StoreRequirementTypeRequest $request): RequirementType
    {
        $this->rejectTakenNameOrCode($request, null);
        $requirementType = RequirementType::create($request->buildTypeAttributes());
        $requirementType->gradeLevels()->sync($request->buildGradeLevelIds());

        return $requirementType;
    }

    private function updateWithinLock(UpdateRequirementTypeRequest $request, int $id): RequirementType
    {
        $requirementType = RequirementType::lockForUpdate()->findOrFail($id);
        $this->rejectTakenNameOrCode($request, $id);
        $requirementType->update($request->buildTypeAttributes());
        $requirementType->gradeLevels()->sync($request->buildGradeLevelIds());

        return $requirementType;
    }

    private function deleteWithinLock(int $id): Response|JsonResponse
    {
        // locked so a checklist write for this type cannot slip in between the used check and the delete
        $requirementType = RequirementType::lockForUpdate()->findOrFail($id);

        if ($requirementType->isUsed()) {
            return response()->json(['message' => self::USED_DELETE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $requirementType->gradeLevels()->detach();
        $requirementType->delete();

        return response()->noContent();
    }

    private function rejectTakenNameOrCode(StoreRequirementTypeRequest $request, ?int $ownId): void
    {
        $isNameTaken = RequirementType::withSameName($request->validated('name'))->when($ownId !== null, fn ($query) => $query->whereKeyNot($ownId))->lockForUpdate()->exists();
        $isCodeTaken = RequirementType::withSameCode($request->validated('code'))->when($ownId !== null, fn ($query) => $query->whereKeyNot($ownId))->lockForUpdate()->exists();
        $takenMessages = [
            ...($isNameTaken ? ['name' => StoreRequirementTypeRequest::NAME_TAKEN_MESSAGE] : []),
            ...($isCodeTaken ? ['code' => StoreRequirementTypeRequest::CODE_TAKEN_MESSAGE] : []),
        ];

        if ($takenMessages !== []) {
            throw ValidationException::withMessages($takenMessages);
        }
    }

    private function saveActiveState(RequirementType $requirementType, bool $isActive): JsonResponse
    {
        $requirementType->forceFill(['is_active' => $isActive])->save();

        return response()->json(['requirement_type' => RequirementTypeResource::make($requirementType->load(self::RELATIONS))]);
    }
}
