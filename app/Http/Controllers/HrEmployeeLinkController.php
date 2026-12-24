<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\CreateEmployeeLoginRequest;
use App\Http\Requests\LinkHrEmployeeUserRequest;
use App\Http\Requests\ListLinkableUsersRequest;
use App\Http\Requests\StoreHrEmployeeRequest;
use App\Http\Resources\HrEmployeeResource;
use App\Http\Resources\LinkableUserResource;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\Role;
use App\Models\User;
use App\Support\EmployeeAuditTrail;
use App\Support\TemporaryPasswordGenerator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class HrEmployeeLinkController extends Controller
{
    use SearchesPaginatedLists;

    public const LOGIN_EXISTS_MESSAGE = 'This employee already has a login.';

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

    public function createLogin(CreateEmployeeLoginRequest $request, int $id): JsonResponse
    {
        Employee::findOrFail($id);

        try {
            $outcome = DB::transaction(fn () => $this->createLoginWithinLock($request, $id), Employee::TRANSACTION_ATTEMPTS);
        } catch (UniqueConstraintViolationException) {
            // two employees sharing an email pass the unique rule twice; the index is the final guard
            throw ValidationException::withMessages(['email' => ParentAccountController::EMAIL_TAKEN_MESSAGE]);
        }

        if ($outcome instanceof JsonResponse) {
            return $outcome;
        }

        return response()->json([
            'employee' => HrEmployeeResource::make($outcome['employee']->load(self::RELATIONS)),
            'temporary_password' => $outcome['temporaryPassword'],
        ], Response::HTTP_CREATED);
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

    /** @return array{employee: Employee, temporaryPassword: string}|JsonResponse */
    private function createLoginWithinLock(CreateEmployeeLoginRequest $request, int $id): array|JsonResponse
    {
        $employee = Employee::lockForUpdate()->findOrFail($id);

        if ($employee->isSeparated()) {
            return response()->json(['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($employee->user_id !== null) {
            return response()->json(['message' => self::LOGIN_EXISTS_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $temporaryPassword = TemporaryPasswordGenerator::generate();
        $user = $this->createLoginUser($request, $temporaryPassword);
        $employee->forceFill(['user_id' => $user->id]);
        $changedNames = array_keys($employee->getDirty());
        $employee->save();
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_UPDATE, $changedNames);

        return ['employee' => $employee, 'temporaryPassword' => $temporaryPassword];
    }

    private function createLoginUser(CreateEmployeeLoginRequest $request, string $temporaryPassword): User
    {
        $user = User::create($request->buildLoginAttributes($temporaryPassword));
        $user->forceFill(['must_change_password' => true])->save();
        $user->roles()->attach(Role::whereIn('name', $request->resolveRoleNames())->pluck('id'));

        return $user;
    }

    private function rejectLinkedElsewhere(int $id, ?int $userId): void
    {
        if ($userId === null || ! Employee::where('user_id', $userId)->whereKeyNot($id)->lockForUpdate()->exists()) {
            return;
        }

        throw ValidationException::withMessages(['user_id' => StoreHrEmployeeRequest::USER_LINKED_MESSAGE]);
    }
}
