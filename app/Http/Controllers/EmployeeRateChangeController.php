<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreEmployeeRateChangeRequest;
use App\Http\Resources\EmployeeRateChangeResource;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\EmployeeRateChange;
use App\Support\EmployeeAuditTrail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class EmployeeRateChangeController extends Controller
{
    private const RELATIONS = ['recordedBy'];

    private const LIST_AUDIT_FIELDS = ['rate_changes'];

    private const CREATE_AUDIT_FIELDS = ['rate'];

    public function listRateChanges(Request $request, int $id): JsonResponse
    {
        $employee = Employee::findOrFail($id);
        $rateChanges = $employee->rateChanges()->with(self::RELATIONS)->orderByDesc('effective_date')->orderByDesc('id')->get();
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_VIEW_SENSITIVE, self::LIST_AUDIT_FIELDS);

        return response()->json([
            'rate_changes' => EmployeeRateChangeResource::collection($rateChanges),
            'current_rate' => EmployeeRateChangeResource::summarise($employee->findCurrentRateChange()),
        ]);
    }

    public function createRateChange(StoreEmployeeRateChangeRequest $request, int $id): JsonResponse
    {
        Employee::findOrFail($id);
        $rateChange = DB::transaction(fn () => $this->createWithinLock($request, $id), Employee::TRANSACTION_ATTEMPTS);

        if ($rateChange === null) {
            return response()->json(['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json([
            'rate_change' => EmployeeRateChangeResource::make($rateChange->load(self::RELATIONS)),
            'current_rate' => EmployeeRateChangeResource::summarise($rateChange->employee->findCurrentRateChange()),
        ], Response::HTTP_CREATED);
    }

    private function createWithinLock(StoreEmployeeRateChangeRequest $request, int $id): ?EmployeeRateChange
    {
        $employee = Employee::lockForUpdate()->findOrFail($id);

        if ($employee->isSeparated()) {
            return null;
        }

        $this->rejectStaleEffectiveDate($employee, $request->validated('effective_date'));
        $rateChange = $employee->rateChanges()->create([
            'pay_basis' => $employee->pay_basis,
            'rate' => $request->validated('rate'),
            'effective_date' => $request->validated('effective_date'),
            'reason' => $request->validated('reason'),
            'approved_by' => $request->validated('approved_by'),
            'recorded_by_user_id' => $request->user()->id,
        ]);
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_RATE_CHANGE, self::CREATE_AUDIT_FIELDS);

        return $rateChange->setRelation('employee', $employee);
    }

    // re-checked under the employee lock, because two requests can pass the request-level check together
    private function rejectStaleEffectiveDate(Employee $employee, string $effectiveDate): void
    {
        $latestRateChange = $employee->findLatestRateChange();

        if ($latestRateChange === null || $effectiveDate > $latestRateChange->effective_date->toDateString()) {
            return;
        }

        throw ValidationException::withMessages(['effective_date' => StoreEmployeeRateChangeRequest::EFFECTIVE_DATE_MESSAGE]);
    }
}
