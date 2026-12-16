<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreEmployeeLoanRequest;
use App\Http\Requests\UpdateEmployeeLoanRequest;
use App\Http\Resources\EmployeeLoanDetailResource;
use App\Http\Resources\EmployeeLoanResource;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\PaySchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EmployeeLoanController extends Controller
{
    public const NOT_EDITABLE_MESSAGE = 'Only an active loan without payments can be edited.';

    public const NOT_CANCELLABLE_MESSAGE = 'Only an active loan can be cancelled.';

    public const DETAIL_RELATIONS = ['payItemType', 'payments.payPeriod', 'payments.recordedBy'];

    public function listLoans(int $id): JsonResponse
    {
        $loans = Employee::findOrFail($id)->loans()->with('payItemType')->withExists(['payments', 'reservedPayrollItems'])->orderByDesc('start_date')->orderByDesc('id')->get();

        return response()->json(['loans' => EmployeeLoanResource::collection($loans)]);
    }

    public function showLoan(int $id): JsonResponse
    {
        return response()->json(['loan' => EmployeeLoanDetailResource::make(EmployeeLoan::with(self::DETAIL_RELATIONS)->findOrFail($id))]);
    }

    public function createLoan(StoreEmployeeLoanRequest $request, int $id): JsonResponse
    {
        Employee::findOrFail($id);
        $loan = DB::transaction(fn () => $this->createWithinLock($request, $id), PaySchedule::TRANSACTION_ATTEMPTS);

        if ($loan === null) {
            return $this->buildRefusal(HrEmployeeController::SEPARATED_EDIT_MESSAGE);
        }

        return response()->json(['loan' => EmployeeLoanDetailResource::make($loan->load(self::DETAIL_RELATIONS))], Response::HTTP_CREATED);
    }

    public function updateLoan(UpdateEmployeeLoanRequest $request, int $id): JsonResponse
    {
        // read before the transaction opens, so the employee lock is its first statement
        $employeeId = EmployeeLoan::findOrFail($id)->employee_id;

        return DB::transaction(fn () => $this->updateWithinLock($request, $id, $employeeId), PaySchedule::TRANSACTION_ATTEMPTS);
    }

    public function cancelLoan(int $id): JsonResponse
    {
        EmployeeLoan::findOrFail($id);

        return DB::transaction(fn () => $this->cancelWithinLock($id), PaySchedule::TRANSACTION_ATTEMPTS);
    }

    private function createWithinLock(StoreEmployeeLoanRequest $request, int $id): ?EmployeeLoan
    {
        $employee = Employee::lockForUpdate()->findOrFail($id);

        if ($employee->isSeparated()) {
            return null;
        }

        $loan = $employee->loans()->make($request->validated());
        $loan->forceFill(['balance' => $request->validated('principal')])->save();

        return $loan;
    }

    private function updateWithinLock(UpdateEmployeeLoanRequest $request, int $id, int $employeeId): JsonResponse
    {
        $employee = Employee::lockForUpdate()->findOrFail($employeeId);

        if ($employee->isSeparated()) {
            return $this->buildRefusal(HrEmployeeController::SEPARATED_EDIT_MESSAGE);
        }

        $loan = EmployeeLoan::lockForUpdate()->findOrFail($id);

        if ($loan->isActive() && $loan->hasReservedPayrollItems()) {
            return $this->buildRefusal(EmployeeLoan::RESERVED_MESSAGE);
        }

        if (! $loan->isEditable()) {
            return $this->buildRefusal(self::NOT_EDITABLE_MESSAGE);
        }

        $loan->fill($request->validated())->forceFill(['balance' => $request->validated('principal')])->save();

        return response()->json(['loan' => EmployeeLoanDetailResource::make($loan->load(self::DETAIL_RELATIONS))]);
    }

    private function cancelWithinLock(int $id): JsonResponse
    {
        $loan = EmployeeLoan::lockForUpdate()->findOrFail($id);

        if (! $loan->isActive()) {
            return $this->buildRefusal(self::NOT_CANCELLABLE_MESSAGE);
        }

        if ($loan->hasReservedPayrollItems()) {
            return $this->buildRefusal(EmployeeLoan::RESERVED_MESSAGE);
        }

        $loan->forceFill(['status' => EmployeeLoan::STATUS_CANCELLED, 'cancelled_at' => now()])->save();

        return response()->json(['loan' => EmployeeLoanDetailResource::make($loan->load(self::DETAIL_RELATIONS))]);
    }

    private function buildRefusal(string $message): JsonResponse
    {
        return response()->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
