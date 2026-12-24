<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListHrCatalogRequest;
use App\Http\Requests\ListProgramsRequest;
use App\Http\Requests\SelfServiceRequest;
use App\Http\Requests\StoreDepartmentRequest;
use App\Http\Requests\StoreLeaveTypeRequest;
use App\Http\Requests\UpdateLeaveTypeRequest;
use App\Http\Resources\LeaveTypeResource;
use App\Http\Resources\SelfLeaveTypeResource;
use App\Models\LeaveType;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class LeaveTypeController extends Controller
{
    use SearchesPaginatedLists;

    public const STATUTORY_LOCKED_MESSAGE = 'A statutory leave type cannot be deactivated or deleted.';

    public const USED_DELETE_MESSAGE = 'The leave type has balances or requests and cannot be deleted. Deactivate it instead.';

    private const SEARCH_COLUMNS = ['code', 'name'];

    public function listTypes(ListHrCatalogRequest $request): JsonResponse
    {
        $listQuery = LeaveType::query()
            ->withExists(['balances', 'requests'])
            ->when($request->filled('status'), fn ($query) => $query->where('is_active', $request->validated('status') === ListProgramsRequest::STATUS_ACTIVE))
            ->orderBy('name')
            ->orderBy('id');
        $this->applySearch($listQuery, (string) $request->validated('search'));

        return response()->json(['leave_types' => LeaveTypeResource::collection($listQuery->get())]);
    }

    // an unpaginated picker, like the */active lists: the types this employee can file for without HR confirmation
    public function listOwnTypes(SelfServiceRequest $request): JsonResponse
    {
        $employee = $request->findOwnEmployee();
        $today = CarbonImmutable::today();
        $eligibleTypes = LeaveType::where('is_active', true)
            ->where('requires_confirmation', false)
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->filter(fn (LeaveType $leaveType) => $leaveType->isEligible($employee, $today))
            ->values();

        return response()->json(['leave_types' => SelfLeaveTypeResource::collection($eligibleTypes)]);
    }

    public function showType(int $id): JsonResponse
    {
        return response()->json(['leave_type' => LeaveTypeResource::make(LeaveType::findOrFail($id))]);
    }

    public function createType(StoreLeaveTypeRequest $request): JsonResponse
    {
        $leaveType = DB::transaction(fn () => $this->createWithinLock($request), LeaveType::TRANSACTION_ATTEMPTS);

        return response()->json(['leave_type' => LeaveTypeResource::make($leaveType)], Response::HTTP_CREATED);
    }

    public function updateType(UpdateLeaveTypeRequest $request, int $id): JsonResponse
    {
        LeaveType::findOrFail($id);
        $leaveType = DB::transaction(fn () => $this->updateWithinLock($request, $id), LeaveType::TRANSACTION_ATTEMPTS);

        return response()->json(['leave_type' => LeaveTypeResource::make($leaveType)]);
    }

    public function deactivateType(int $id): JsonResponse
    {
        LeaveType::findOrFail($id);

        return DB::transaction(fn () => $this->deactivateWithinLock($id), LeaveType::TRANSACTION_ATTEMPTS);
    }

    // a reactivated type accrues from today on, never back-credited for the time it was inactive
    public function reactivateType(int $id): JsonResponse
    {
        $leaveType = LeaveType::findOrFail($id);
        $leaveType->forceFill(['is_active' => true, 'accrual_starts_on' => CarbonImmutable::today()->toDateString()])->save();

        return response()->json(['leave_type' => LeaveTypeResource::make($leaveType)]);
    }

    public function deleteType(int $id): Response|JsonResponse
    {
        LeaveType::findOrFail($id);

        return DB::transaction(fn () => $this->deleteWithinLock($id), LeaveType::TRANSACTION_ATTEMPTS);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function createWithinLock(StoreLeaveTypeRequest $request): LeaveType
    {
        $this->rejectTakenCodeOrName($request, null);
        $leaveType = new LeaveType($request->buildTypeAttributes());
        $leaveType->forceFill(['accrual_starts_on' => CarbonImmutable::today()->toDateString()])->save();

        return $leaveType;
    }

    private function updateWithinLock(UpdateLeaveTypeRequest $request, int $id): LeaveType
    {
        $leaveType = LeaveType::lockForUpdate()->findOrFail($id);
        $this->rejectTakenCodeOrName($request, $id);
        $leaveType->fill($request->buildTypeAttributes());

        // the new rule applies from the next due date, so the start moves to today
        if ($leaveType->isDirty(LeaveType::ACCRUAL_RULE_COLUMNS)) {
            $leaveType->forceFill(['accrual_starts_on' => CarbonImmutable::today()->toDateString()]);
        }

        $leaveType->save();

        return $leaveType;
    }

    private function deactivateWithinLock(int $id): JsonResponse
    {
        $leaveType = LeaveType::lockForUpdate()->findOrFail($id);

        if ($leaveType->is_statutory) {
            return $this->buildRefusal(self::STATUTORY_LOCKED_MESSAGE);
        }

        $leaveType->forceFill(['is_active' => false])->save();

        return response()->json(['leave_type' => LeaveTypeResource::make($leaveType)]);
    }

    private function deleteWithinLock(int $id): Response|JsonResponse
    {
        // locked so a balance or request write for this type cannot slip in between the used check and the delete
        $leaveType = LeaveType::lockForUpdate()->findOrFail($id);

        if ($leaveType->is_statutory) {
            return $this->buildRefusal(self::STATUTORY_LOCKED_MESSAGE);
        }

        if ($leaveType->isUsed()) {
            return $this->buildRefusal(self::USED_DELETE_MESSAGE);
        }

        $leaveType->delete();

        return response()->noContent();
    }

    private function rejectTakenCodeOrName(StoreLeaveTypeRequest $request, ?int $ownId): void
    {
        $isCodeTaken = LeaveType::withSameCode($request->validated('code'))
            ->when($ownId !== null, fn ($query) => $query->whereKeyNot($ownId))
            ->lockForUpdate()
            ->exists();

        if ($isCodeTaken) {
            throw ValidationException::withMessages(['code' => StoreDepartmentRequest::CODE_TAKEN_MESSAGE]);
        }

        $isNameTaken = LeaveType::withSameName($request->validated('name'))
            ->when($ownId !== null, fn ($query) => $query->whereKeyNot($ownId))
            ->lockForUpdate()
            ->exists();

        if ($isNameTaken) {
            throw ValidationException::withMessages(['name' => StoreDepartmentRequest::NAME_TAKEN_MESSAGE]);
        }
    }

    private function buildRefusal(string $message): JsonResponse
    {
        return response()->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
