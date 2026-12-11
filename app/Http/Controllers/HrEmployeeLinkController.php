<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\LinkHrEmployeeUserRequest;
use App\Http\Requests\ListLinkableUsersRequest;
use App\Http\Requests\StoreHrEmployeeRequest;
use App\Http\Resources\HrEmployeeResource;
use App\Http\Resources\LinkableUserResource;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\User;
use App\Support\EmployeeAuditTrail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class HrEmployeeLinkController extends Controller
{
    use SearchesPaginatedLists;

    private const SEARCH_COLUMNS = ['name', 'email'];

    private const RELATIONS = ['department', 'position', 'user'];

    public function linkUser(LinkHrEmployeeUserRequest $request, int $id): JsonResponse
    {
        Employee::findOrFail($id);

        return $this->saveLink($request, $id, $request->validated('user_id'));
    }

    public function unlinkUser(Request $request, int $id): JsonResponse
    {
        Employee::findOrFail($id);

        return $this->saveLink($request, $id, null);
    }

    public function listLinkableUsers(ListLinkableUsersRequest $request): JsonResponse
    {
        $listQuery = User::employees()->where('is_active', true)->whereDoesntHave('employee')->orderBy('name')->orderBy('id');
        $this->applySearch($listQuery, (string) $request->validated('search'));

        return response()->json(['users' => LinkableUserResource::collection($listQuery->get())]);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function saveLink(Request $request, int $id, ?int $userId): JsonResponse
    {
        $employee = DB::transaction(fn () => $this->saveLinkWithinLock($request, $id, $userId), Employee::TRANSACTION_ATTEMPTS);

        if ($employee === null) {
            return response()->json(['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json(['employee' => HrEmployeeResource::make($employee->load(self::RELATIONS))]);
    }

    private function saveLinkWithinLock(Request $request, int $id, ?int $userId): ?Employee
    {
        $employee = Employee::lockForUpdate()->findOrFail($id);

        if ($employee->isSeparated()) {
            return null;
        }

        $this->rejectLinkedElsewhere($id, $userId);
        $employee->forceFill(['user_id' => $userId]);
        $changedNames = array_keys($employee->getDirty());
        $employee->save();
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_UPDATE, $changedNames);

        return $employee;
    }

    private function rejectLinkedElsewhere(int $id, ?int $userId): void
    {
        if ($userId === null || ! Employee::where('user_id', $userId)->whereKeyNot($id)->lockForUpdate()->exists()) {
            return;
        }

        throw ValidationException::withMessages(['user_id' => StoreHrEmployeeRequest::USER_LINKED_MESSAGE]);
    }
}
