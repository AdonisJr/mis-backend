<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePreviousEmployerIncomeRequest;
use App\Http\Requests\UpdatePreviousEmployerIncomeRequest;
use App\Http\Resources\PreviousEmployerIncomeResource;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\PreviousEmployerIncome;
use App\Support\EmployeeAuditTrail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class PreviousEmployerIncomeController extends Controller
{
    private const RELATIONS = ['creator', 'updater'];

    private const AUDIT_FIELD = 'previous_employer_incomes';

    public function listIncomes(Request $request, int $id): JsonResponse
    {
        $employee = Employee::findOrFail($id);
        $incomes = PreviousEmployerIncome::with(self::RELATIONS)->where('employee_id', $employee->id)->orderByDesc('year')->get();
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_PAYROLL_VIEW, [self::AUDIT_FIELD]);

        return response()->json(['previous_employer_incomes' => PreviousEmployerIncomeResource::collection($incomes)]);
    }

    public function createIncome(StorePreviousEmployerIncomeRequest $request, int $id): JsonResponse
    {
        $income = DB::transaction(fn () => $this->createWithinLock($request, $id), PreviousEmployerIncome::TRANSACTION_ATTEMPTS);

        return response()->json(['previous_employer_income' => PreviousEmployerIncomeResource::make($income->load(self::RELATIONS))], Response::HTTP_CREATED);
    }

    public function updateIncome(UpdatePreviousEmployerIncomeRequest $request, int $id): JsonResponse
    {
        $income = DB::transaction(fn () => $this->updateWithinLock($request, $id), PreviousEmployerIncome::TRANSACTION_ATTEMPTS);

        return response()->json(['previous_employer_income' => PreviousEmployerIncomeResource::make($income->load(self::RELATIONS))]);
    }

    public function deleteIncome(Request $request, int $id): HttpResponse
    {
        DB::transaction(function () use ($request, $id) {
            $income = PreviousEmployerIncome::findOrFail($id);
            $employee = Employee::lockForUpdate()->findOrFail($income->employee_id);
            $income->delete();
            (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_UPDATE, [self::AUDIT_FIELD]);
        }, PreviousEmployerIncome::TRANSACTION_ATTEMPTS);

        return response()->noContent();
    }

    private function createWithinLock(StorePreviousEmployerIncomeRequest $request, int $employeeId): PreviousEmployerIncome
    {
        $employee = Employee::lockForUpdate()->findOrFail($employeeId);
        $this->assertYearFree($employee->id, (int) $request->validated('year'), null);
        $income = new PreviousEmployerIncome($request->validated());
        $income->forceFill(['employee_id' => $employee->id, 'created_by' => $request->user()->id])->save();
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_CREATE, array_keys($request->validated()));

        return $income;
    }

    private function updateWithinLock(UpdatePreviousEmployerIncomeRequest $request, int $id): PreviousEmployerIncome
    {
        $income = PreviousEmployerIncome::findOrFail($id);
        $employee = Employee::lockForUpdate()->findOrFail($income->employee_id);
        $this->assertYearFree($employee->id, (int) $request->validated('year'), $income->id);
        $income->fill($request->validated())->forceFill(['updated_by' => $request->user()->id])->save();
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_UPDATE, array_keys($request->validated()));

        return $income;
    }

    // the request checked this before the lock; the unique index backs the locked check
    private function assertYearFree(int $employeeId, int $year, ?int $ownId): void
    {
        $isTaken = PreviousEmployerIncome::where('employee_id', $employeeId)
            ->where('year', $year)
            ->when($ownId !== null, fn ($query) => $query->whereKeyNot($ownId))
            ->exists();

        if ($isTaken) {
            throw ValidationException::withMessages(['year' => StorePreviousEmployerIncomeRequest::DUPLICATE_YEAR_MESSAGE]);
        }
    }
}
