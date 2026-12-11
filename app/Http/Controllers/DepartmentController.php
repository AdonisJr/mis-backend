<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListHrCatalogRequest;
use App\Http\Requests\ListProgramsRequest;
use App\Http\Requests\StoreDepartmentRequest;
use App\Http\Requests\UpdateDepartmentRequest;
use App\Http\Resources\DepartmentResource;
use App\Models\Department;
use App\Models\Employee;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class DepartmentController extends Controller
{
    use SearchesPaginatedLists;

    public const USED_DELETE_MESSAGE = 'The department is used by an employee or position and cannot be deleted. Deactivate it instead.';

    private const SEARCH_COLUMNS = ['name', 'code'];

    private const RELATIONS = ['head'];

    public function listDepartments(ListHrCatalogRequest $request): JsonResponse
    {
        $listQuery = Department::with(self::RELATIONS)
            ->withExists(['employees', 'positions'])
            ->when($request->filled('status'), fn ($query) => $query->where('is_active', $request->validated('status') === ListProgramsRequest::STATUS_ACTIVE))
            ->orderBy('name')
            ->orderBy('id');
        $this->applySearch($listQuery, (string) $request->validated('search'));
        $departmentPage = $listQuery->paginate();

        return response()->json([
            'departments' => DepartmentResource::collection($departmentPage->getCollection()),
            'meta' => $this->buildPageMeta($departmentPage),
        ]);
    }

    public function showDepartment(int $id): JsonResponse
    {
        return response()->json(['department' => DepartmentResource::make(Department::with(self::RELATIONS)->findOrFail($id))]);
    }

    public function createDepartment(StoreDepartmentRequest $request): JsonResponse
    {
        $department = DB::transaction(fn () => $this->createWithinLock($request), Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['department' => DepartmentResource::make($department->load(self::RELATIONS))], Response::HTTP_CREATED);
    }

    public function updateDepartment(UpdateDepartmentRequest $request, int $id): JsonResponse
    {
        Department::findOrFail($id);
        $department = DB::transaction(fn () => $this->updateWithinLock($request, $id), Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['department' => DepartmentResource::make($department->load(self::RELATIONS))]);
    }

    public function deactivateDepartment(int $id): JsonResponse
    {
        return $this->saveActiveState(Department::findOrFail($id), false);
    }

    public function reactivateDepartment(int $id): JsonResponse
    {
        return $this->saveActiveState(Department::findOrFail($id), true);
    }

    public function deleteDepartment(int $id): Response|JsonResponse
    {
        Department::findOrFail($id);

        return DB::transaction(fn () => $this->deleteWithinLock($id), Employee::TRANSACTION_ATTEMPTS);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function createWithinLock(StoreDepartmentRequest $request): Department
    {
        $this->rejectTakenOrSeparatedHead($request, null);

        return Department::create($request->buildDepartmentAttributes());
    }

    private function updateWithinLock(UpdateDepartmentRequest $request, int $id): Department
    {
        $department = Department::lockForUpdate()->findOrFail($id);
        $this->rejectTakenOrSeparatedHead($request, $id);
        $department->update($request->buildDepartmentAttributes());

        return $department;
    }

    private function deleteWithinLock(int $id): Response|JsonResponse
    {
        // locked so an employee or position write for this department cannot slip in between the used check and the delete
        $department = Department::lockForUpdate()->findOrFail($id);

        if ($department->isUsed()) {
            return response()->json(['message' => self::USED_DELETE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $department->delete();

        return response()->noContent();
    }

    private function rejectTakenOrSeparatedHead(StoreDepartmentRequest $request, ?int $ownId): void
    {
        $ownFilter = fn ($query) => $query->when($ownId !== null, fn ($scoped) => $scoped->whereKeyNot($ownId))->lockForUpdate();
        $isNameTaken = $ownFilter(Department::withSameName($request->validated('name')))->exists();
        $isCodeTaken = $request->validated('code') !== null && $ownFilter(Department::withSameCode($request->validated('code')))->exists();
        $takenMessages = [
            ...($isNameTaken ? ['name' => StoreDepartmentRequest::NAME_TAKEN_MESSAGE] : []),
            ...($isCodeTaken ? ['code' => StoreDepartmentRequest::CODE_TAKEN_MESSAGE] : []),
            ...($this->isHeadSeparated($request) ? ['head_employee_id' => StoreDepartmentRequest::HEAD_SEPARATED_MESSAGE] : []),
        ];

        if ($takenMessages !== []) {
            throw ValidationException::withMessages($takenMessages);
        }
    }

    private function isHeadSeparated(StoreDepartmentRequest $request): bool
    {
        $headId = $request->validated('head_employee_id');

        return $headId !== null && Employee::whereKey($headId)->where('employment_status', Employee::STATUS_SEPARATED)->lockForUpdate()->exists();
    }

    private function saveActiveState(Department $department, bool $isActive): JsonResponse
    {
        $department->forceFill(['is_active' => $isActive])->save();

        return response()->json(['department' => DepartmentResource::make($department->load(self::RELATIONS))]);
    }
}
