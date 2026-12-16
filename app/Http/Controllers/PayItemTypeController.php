<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListPayItemTypesRequest;
use App\Http\Requests\StoreDepartmentRequest;
use App\Http\Requests\StorePayItemTypeRequest;
use App\Http\Requests\UpdatePayItemTypeRequest;
use App\Http\Resources\PayItemTypeResource;
use App\Models\PayItemType;
use App\Models\PaySchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class PayItemTypeController extends Controller
{
    use SearchesPaginatedLists;

    public const SYSTEM_DELETE_MESSAGE = 'A system pay item type cannot be deleted.';

    public const USED_DELETE_MESSAGE = 'The pay item type is used by a recurring item, loan or payroll run and cannot be deleted.';

    private const SEARCH_COLUMNS = ['code', 'name'];

    private const RELATIONS = ['account'];

    public function listTypes(ListPayItemTypesRequest $request): JsonResponse
    {
        $listQuery = PayItemType::with(self::RELATIONS)
            ->withExists(['recurringItems', 'loans', 'payrollRunItems', 'payrollRunAdjustments'])
            ->when($request->filled('kind'), fn ($query) => $query->where('kind', $request->validated('kind')))
            // earning sorts after deduction alphabetically, and the catalog lists earnings first
            ->orderByDesc('kind')
            ->orderBy('name')
            ->orderBy('id');
        $this->applySearch($listQuery, (string) $request->validated('search'));

        return response()->json(['pay_item_types' => PayItemTypeResource::collection($listQuery->get())]);
    }

    public function showType(int $id): JsonResponse
    {
        return response()->json(['pay_item_type' => PayItemTypeResource::make(PayItemType::with(self::RELATIONS)->findOrFail($id))]);
    }

    public function createType(StorePayItemTypeRequest $request): JsonResponse
    {
        $payItemType = DB::transaction(fn () => $this->createWithinLock($request), PaySchedule::TRANSACTION_ATTEMPTS);

        return response()->json(['pay_item_type' => PayItemTypeResource::make($payItemType->load(self::RELATIONS))], Response::HTTP_CREATED);
    }

    public function updateType(UpdatePayItemTypeRequest $request, int $id): JsonResponse
    {
        PayItemType::findOrFail($id);
        $payItemType = DB::transaction(fn () => $this->updateWithinLock($request, $id), PaySchedule::TRANSACTION_ATTEMPTS);

        return response()->json(['pay_item_type' => PayItemTypeResource::make($payItemType->load(self::RELATIONS))]);
    }

    public function deleteType(int $id): Response|JsonResponse
    {
        PayItemType::findOrFail($id);

        return DB::transaction(fn () => $this->deleteWithinLock($id), PaySchedule::TRANSACTION_ATTEMPTS);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function createWithinLock(StorePayItemTypeRequest $request): PayItemType
    {
        $this->rejectTakenCodeOrName($request, null);

        return PayItemType::create($request->buildTypeAttributes());
    }

    private function updateWithinLock(UpdatePayItemTypeRequest $request, int $id): PayItemType
    {
        $payItemType = PayItemType::lockForUpdate()->findOrFail($id);
        $this->rejectTakenCodeOrName($request, $id);
        $payItemType->update($request->buildTypeAttributes());

        return $payItemType;
    }

    private function deleteWithinLock(int $id): Response|JsonResponse
    {
        // locked so a recurring item or loan write for this type cannot slip in between the used check and the delete
        $payItemType = PayItemType::lockForUpdate()->findOrFail($id);

        if ($payItemType->is_system) {
            return $this->buildRefusal(self::SYSTEM_DELETE_MESSAGE);
        }

        if ($payItemType->isUsed()) {
            return $this->buildRefusal(self::USED_DELETE_MESSAGE);
        }

        $payItemType->delete();

        return response()->noContent();
    }

    private function rejectTakenCodeOrName(StorePayItemTypeRequest $request, ?int $ownId): void
    {
        $ownFilter = fn ($query) => $query->when($ownId !== null, fn ($scoped) => $scoped->whereKeyNot($ownId))->lockForUpdate();
        $takenMessages = [
            ...($ownFilter(PayItemType::withSameCode($request->validated('code')))->exists() ? ['code' => StoreDepartmentRequest::CODE_TAKEN_MESSAGE] : []),
            ...($ownFilter(PayItemType::withSameName($request->validated('name')))->exists() ? ['name' => StoreDepartmentRequest::NAME_TAKEN_MESSAGE] : []),
        ];

        if ($takenMessages !== []) {
            throw ValidationException::withMessages($takenMessages);
        }
    }

    private function buildRefusal(string $message): JsonResponse
    {
        return response()->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
