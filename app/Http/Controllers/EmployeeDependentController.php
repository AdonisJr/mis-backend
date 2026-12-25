<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveEmployeeDependentRequest;
use App\Http\Resources\EmployeeDependentResource;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\EmployeeDependent;
use App\Support\EmployeeAuditTrail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EmployeeDependentController extends Controller
{
    private const COVERAGE_RELATION = 'activeEnrollments';

    public function listDependents(int $id): JsonResponse
    {
        $dependents = Employee::findOrFail($id)->dependents()->withExists(self::COVERAGE_RELATION)->get();

        return response()->json(['dependents' => EmployeeDependentResource::collection($dependents)]);
    }

    public function createDependent(SaveEmployeeDependentRequest $request, int $id): JsonResponse
    {
        Employee::findOrFail($id);
        $dependent = DB::transaction(fn () => $this->createWithinLock($request, $id), Employee::TRANSACTION_ATTEMPTS);

        if ($dependent === null) {
            return $this->buildRefusal(HrEmployeeController::SEPARATED_EDIT_MESSAGE);
        }

        return response()->json(['dependent' => EmployeeDependentResource::make($dependent->loadExists(self::COVERAGE_RELATION))], Response::HTTP_CREATED);
    }

    public function updateDependent(SaveEmployeeDependentRequest $request, int $id): JsonResponse
    {
        // read before the transaction opens, so the employee lock is its first statement
        $employeeId = EmployeeDependent::findOrFail($id)->employee_id;
        $dependent = DB::transaction(fn () => $this->updateWithinLock($request, $employeeId), Employee::TRANSACTION_ATTEMPTS);

        if ($dependent === null) {
            return $this->buildRefusal(HrEmployeeController::SEPARATED_EDIT_MESSAGE);
        }

        return response()->json(['dependent' => EmployeeDependentResource::make($dependent->loadExists(self::COVERAGE_RELATION))]);
    }

    public function deleteDependent(Request $request, int $id): Response|JsonResponse
    {
        $employeeId = EmployeeDependent::findOrFail($id)->employee_id;
        $refusal = DB::transaction(fn () => $this->deleteWithinLock($request, $employeeId), Employee::TRANSACTION_ATTEMPTS);

        return $refusal === null ? response()->noContent() : $this->buildRefusal($refusal);
    }

    private function createWithinLock(SaveEmployeeDependentRequest $request, int $id): ?EmployeeDependent
    {
        $employee = Employee::lockForUpdate()->findOrFail($id);

        if ($employee->isSeparated()) {
            return null;
        }

        $dependentAttributes = $request->buildDependentAttributes();
        $dependent = $employee->dependents()->create($dependentAttributes);
        $filledNames = array_keys(array_filter($dependentAttributes, fn ($attributeValue) => $attributeValue !== null));
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_CREATE, $this->prefixFieldNames($filledNames));

        return $dependent;
    }

    private function updateWithinLock(SaveEmployeeDependentRequest $request, int $employeeId): ?EmployeeDependent
    {
        $employee = Employee::lockForUpdate()->findOrFail($employeeId);

        if ($employee->isSeparated()) {
            return null;
        }

        $dependent = EmployeeDependent::lockForUpdate()->findOrFail((int) $request->route('id'));
        $dependent->fill($request->buildDependentAttributes());
        $changedNames = array_keys($dependent->getDirty());
        $dependent->save();

        if ($changedNames !== []) {
            (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_UPDATE, $this->prefixFieldNames($changedNames));
        }

        return $dependent;
    }

    /** @return string|null the refusal message, or null when the dependent was deleted */
    private function deleteWithinLock(Request $request, int $employeeId): ?string
    {
        $employee = Employee::lockForUpdate()->findOrFail($employeeId);

        if ($employee->isSeparated()) {
            return HrEmployeeController::SEPARATED_EDIT_MESSAGE;
        }

        $dependent = EmployeeDependent::lockForUpdate()->findOrFail((int) $request->route('id'));

        if ($dependent->activeEnrollments()->exists()) {
            return EmployeeDependent::COVERED_DELETE_MESSAGE;
        }

        $dependent->delete();
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_UPDATE, [EmployeeDependent::AUDIT_FIELD]);

        return null;
    }

    /**
     * @param  list<string>  $fieldNames
     * @return list<string>
     */
    private function prefixFieldNames(array $fieldNames): array
    {
        return array_map(fn (string $fieldName) => EmployeeDependent::AUDIT_PREFIX.$fieldName, $fieldNames);
    }

    private function buildRefusal(string $message): JsonResponse
    {
        return response()->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
