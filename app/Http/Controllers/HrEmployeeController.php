<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListHrEmployeesRequest;
use App\Http\Requests\SeparateHrEmployeeRequest;
use App\Http\Requests\StoreHrEmployeeRequest;
use App\Http\Requests\UpdateHrEmployeeRequest;
use App\Http\Resources\HrEmployeeResource;
use App\Http\Resources\HrEmployeeRowResource;
use App\Models\BenefitEnrollment;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Support\EmployeeAuditTrail;
use App\Support\EmployeeNumberAllocator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class HrEmployeeController extends Controller
{
    use SearchesPaginatedLists;

    public const SEPARATED_EDIT_MESSAGE = 'A separated employee cannot be edited.';

    public const SEPARATED_DELETE_MESSAGE = 'A separated employee is kept and cannot be deleted.';

    public const HAS_HISTORY_MESSAGE = 'The employee has rate changes, documents, contracts, recurring items, loans, time records, leave records or payroll runs and cannot be deleted.';

    public const ALREADY_SEPARATED_MESSAGE = 'The employee is already separated.';

    private const SEARCH_COLUMNS = ['employee_no', 'last_name', 'first_name', 'middle_name'];

    private const RELATIONS = ['department', 'position', 'user'];

    public function listEmployees(ListHrEmployeesRequest $request): JsonResponse
    {
        $listQuery = Employee::with(self::RELATIONS)
            ->when($request->filled('status'), fn ($query) => $query->where('employment_status', $request->validated('status')), fn ($query) => $query->active())
            ->when($request->filled('department_id'), fn ($query) => $query->where('department_id', $request->validated('department_id')))
            ->when($request->filled('position_id'), fn ($query) => $query->where('position_id', $request->validated('position_id')))
            ->when($request->filled('employment_type'), fn ($query) => $query->where('employment_type', $request->validated('employment_type')))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id');
        $this->applySearch($listQuery, (string) $request->validated('search'));
        $employeePage = $listQuery->paginate();

        return response()->json([
            'employees' => HrEmployeeRowResource::collection($employeePage->getCollection()),
            'meta' => $this->buildPageMeta($employeePage),
        ]);
    }

    public function showEmployee(Request $request, int $id): JsonResponse
    {
        $employee = Employee::with(self::RELATIONS)->findOrFail($id);
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_VIEW_SENSITIVE, Employee::PAY_PROFILE_FIELDS);

        return response()->json(['employee' => HrEmployeeResource::make($employee)]);
    }

    public function createEmployee(StoreHrEmployeeRequest $request): JsonResponse
    {
        $employee = DB::transaction(fn () => $this->createWithinLock($request), Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['employee' => HrEmployeeResource::make($employee->load(self::RELATIONS))], Response::HTTP_CREATED);
    }

    public function updateEmployee(UpdateHrEmployeeRequest $request, int $id): JsonResponse
    {
        Employee::findOrFail($id);
        $employee = DB::transaction(fn () => $this->updateWithinLock($request, $id), Employee::TRANSACTION_ATTEMPTS);

        if ($employee === null) {
            return $this->buildRefusal(self::SEPARATED_EDIT_MESSAGE);
        }

        return response()->json(['employee' => HrEmployeeResource::make($employee->load(self::RELATIONS))]);
    }

    public function deleteEmployee(int $id): Response|JsonResponse
    {
        Employee::findOrFail($id);

        return DB::transaction(fn () => $this->deleteWithinLock($id), Employee::TRANSACTION_ATTEMPTS);
    }

    public function separateEmployee(SeparateHrEmployeeRequest $request, int $id): JsonResponse
    {
        Employee::findOrFail($id);
        $employee = DB::transaction(fn () => $this->separateWithinLock($request, $id), Employee::TRANSACTION_ATTEMPTS);

        if ($employee === null) {
            return $this->buildRefusal(self::ALREADY_SEPARATED_MESSAGE);
        }

        return response()->json(['employee' => HrEmployeeResource::make($employee->load(self::RELATIONS))]);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    private function createWithinLock(StoreHrEmployeeRequest $request): Employee
    {
        $employeeAttributes = $request->buildEmployeeAttributes();
        $userId = $request->validated('user_id');
        $this->rejectLinkedUser($userId);

        $employee = new Employee($employeeAttributes);
        $employee->forceFill([
            'employee_no' => EmployeeNumberAllocator::allocateNext(),
            'employment_status' => Employee::STATUS_ACTIVE,
            'user_id' => $userId,
        ])->save();
        $employee->assignDefaultPaySchedule();
        $employee->assignDefaultWorkSchedule();

        $filledNames = array_keys(array_filter([...$employeeAttributes, 'user_id' => $userId], fn ($attributeValue) => $attributeValue !== null));
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_CREATE, $filledNames);

        return $employee;
    }

    private function updateWithinLock(UpdateHrEmployeeRequest $request, int $id): ?Employee
    {
        $employee = Employee::lockForUpdate()->findOrFail($id);

        if ($employee->isSeparated()) {
            return null;
        }

        $employee->fill($request->buildEmployeeAttributes());
        $employee->forceFill(['employment_status' => $request->validated('employment_status')]);
        $changedNames = array_keys($employee->getDirty());
        $employee->save();
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_UPDATE, $changedNames);

        return $employee;
    }

    private function deleteWithinLock(int $id): Response|JsonResponse
    {
        // locked so a rate, document or contract write cannot slip in between the history check and the delete
        $employee = Employee::lockForUpdate()->findOrFail($id);

        if ($employee->isSeparated()) {
            return $this->buildRefusal(self::SEPARATED_DELETE_MESSAGE);
        }

        if ($employee->hasHistory()) {
            return $this->buildRefusal(self::HAS_HISTORY_MESSAGE);
        }

        $employee->delete();

        return response()->noContent();
    }

    private function separateWithinLock(SeparateHrEmployeeRequest $request, int $id): ?Employee
    {
        $employee = Employee::lockForUpdate()->findOrFail($id);

        if ($employee->isSeparated()) {
            return null;
        }

        $employee->forceFill([
            'employment_status' => Employee::STATUS_SEPARATED,
            'separation_date' => $request->validated('separation_date'),
            'separation_reason' => $request->validated('separation_reason'),
        ]);
        $changedNames = array_keys($employee->getDirty());
        $employee->save();
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_UPDATE, $changedNames);
        $this->endBenefitEnrollments($request, $employee);

        return $employee;
    }

    private function endBenefitEnrollments(Request $request, Employee $employee): void
    {
        $separationDate = $employee->separation_date->toDateString();
        $enrollments = $employee->benefitEnrollments()
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>', $separationDate))
            ->lockForUpdate()
            ->get();

        if ($enrollments->isEmpty()) {
            return;
        }

        $enrollments->each(fn (BenefitEnrollment $enrollment) => $this->closeEnrollment($enrollment, $separationDate));
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_UPDATE, BenefitEnrollment::ENDED_AUDIT_FIELDS);
    }

    // one that never started and was never charged is removed; any other keeps what approved runs charged, so nothing blocks a separation
    private function closeEnrollment(BenefitEnrollment $enrollment, string $separationDate): void
    {
        $effectiveDate = $enrollment->effective_date->toDateString();
        $lockedThrough = $enrollment->findLockedThrough();

        if ($lockedThrough === null && $effectiveDate > $separationDate) {
            $enrollment->delete();

            return;
        }

        $endDate = max($effectiveDate, $separationDate, (string) $lockedThrough);
        $currentEndDate = $enrollment->end_date?->toDateString();

        // separation only ever shortens an enrollment, never moves an earlier end date later
        if ($currentEndDate !== null && $currentEndDate < $endDate) {
            $endDate = $currentEndDate;
        }

        $enrollment->forceFill(['status' => BenefitEnrollment::STATUS_ENDED, 'end_date' => $endDate])->save();
    }

    private function rejectLinkedUser(?int $userId): void
    {
        if ($userId === null || ! Employee::where('user_id', $userId)->lockForUpdate()->exists()) {
            return;
        }

        throw ValidationException::withMessages(['user_id' => StoreHrEmployeeRequest::USER_LINKED_MESSAGE]);
    }

    private function buildRefusal(string $message): JsonResponse
    {
        return response()->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
