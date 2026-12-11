<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListPositionsRequest;
use App\Http\Requests\ListProgramsRequest;
use App\Http\Requests\StorePositionRequest;
use App\Http\Requests\UpdatePositionRequest;
use App\Http\Resources\PositionResource;
use App\Models\Employee;
use App\Models\Position;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class PositionController extends Controller
{
    use SearchesPaginatedLists;

    public const USED_DELETE_MESSAGE = 'The position is used by an employee or contract and cannot be deleted. Deactivate it instead.';

    private const SEARCH_COLUMNS = ['title'];

    private const RELATIONS = ['department'];

    public function listPositions(ListPositionsRequest $request): JsonResponse
    {
        $listQuery = Position::with(self::RELATIONS)
            ->withExists(['employees', 'contracts'])
            ->when($request->filled('status'), fn ($query) => $query->where('is_active', $request->validated('status') === ListProgramsRequest::STATUS_ACTIVE))
            ->when($request->filled('department_id'), fn ($query) => $query->where('department_id', $request->validated('department_id')))
            ->orderBy('title')
            ->orderBy('id');
        $this->applySearch($listQuery, (string) $request->validated('search'));
        $positionPage = $listQuery->paginate();

        return response()->json([
            'positions' => PositionResource::collection($positionPage->getCollection()),
            'meta' => $this->buildPageMeta($positionPage),
        ]);
    }

    public function showPosition(int $id): JsonResponse
    {
        return response()->json(['position' => PositionResource::make(Position::with(self::RELATIONS)->findOrFail($id))]);
    }

    public function createPosition(StorePositionRequest $request): JsonResponse
    {
        $position = DB::transaction(fn () => $this->createWithinLock($request), Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['position' => PositionResource::make($position->load(self::RELATIONS))], Response::HTTP_CREATED);
    }

    public function updatePosition(UpdatePositionRequest $request, int $id): JsonResponse
    {
        Position::findOrFail($id);
        $position = DB::transaction(fn () => $this->updateWithinLock($request, $id), Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['position' => PositionResource::make($position->load(self::RELATIONS))]);
    }

    public function deactivatePosition(int $id): JsonResponse
    {
        return $this->saveActiveState(Position::findOrFail($id), false);
    }

    public function reactivatePosition(int $id): JsonResponse
    {
        return $this->saveActiveState(Position::findOrFail($id), true);
    }

    public function deletePosition(int $id): Response|JsonResponse
    {
        Position::findOrFail($id);

        return DB::transaction(fn () => $this->deleteWithinLock($id), Employee::TRANSACTION_ATTEMPTS);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function createWithinLock(StorePositionRequest $request): Position
    {
        $this->rejectTakenTitle($request, null);

        return Position::create($request->buildPositionAttributes());
    }

    private function updateWithinLock(UpdatePositionRequest $request, int $id): Position
    {
        $position = Position::lockForUpdate()->findOrFail($id);
        $this->rejectTakenTitle($request, $id);
        $position->update($request->buildPositionAttributes());

        return $position;
    }

    private function deleteWithinLock(int $id): Response|JsonResponse
    {
        // locked so an employee or contract write for this position cannot slip in between the used check and the delete
        $position = Position::lockForUpdate()->findOrFail($id);

        if ($position->isUsed()) {
            return response()->json(['message' => self::USED_DELETE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $position->delete();

        return response()->noContent();
    }

    private function rejectTakenTitle(StorePositionRequest $request, ?int $ownId): void
    {
        $isTitleTaken = Position::withSameTitle($request->validated('title'))->when($ownId !== null, fn ($query) => $query->whereKeyNot($ownId))->lockForUpdate()->exists();

        if ($isTitleTaken) {
            throw ValidationException::withMessages(['title' => StorePositionRequest::TITLE_TAKEN_MESSAGE]);
        }
    }

    private function saveActiveState(Position $position, bool $isActive): JsonResponse
    {
        $position->forceFill(['is_active' => $isActive])->save();

        return response()->json(['position' => PositionResource::make($position->load(self::RELATIONS))]);
    }
}
