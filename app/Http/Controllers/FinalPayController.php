<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreFinalPayRunRequest;
use App\Http\Resources\PayrollRunResource;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\PayrollRun;
use App\Support\EmployeeAuditTrail;
use App\Support\FinalPaySummaryBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class FinalPayController extends Controller
{
    public const NOT_SEPARATED_MESSAGE = 'Final pay is only for a separated employee.';

    public const HAS_FINAL_PAY_MESSAGE = 'The employee already has a final pay run.';

    public const OPEN_RUNS_BEFORE_SEPARATION_MESSAGE = 'Approve or cancel the employee\'s payroll runs dated on or before the separation date first.';

    private const AUDIT_FIELD = 'final_pay';

    public function showSummary(Request $request, int $id): JsonResponse
    {
        $employee = Employee::findOrFail($id);

        if (! $employee->isSeparated()) {
            return $this->buildRefusal(self::NOT_SEPARATED_MESSAGE);
        }

        $summary = (new FinalPaySummaryBuilder($employee))->build();
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_PAYROLL_VIEW, [self::AUDIT_FIELD]);

        return response()->json(['final_pay' => $summary]);
    }

    public function createRun(StoreFinalPayRunRequest $request, int $id): JsonResponse
    {
        return DB::transaction(fn () => $this->createWithinLock($request, $id), PayrollRun::TRANSACTION_ATTEMPTS);
    }

    // the employee row is locked first, so two creates for one employee are serialised
    private function createWithinLock(StoreFinalPayRunRequest $request, int $id): JsonResponse
    {
        $employee = Employee::lockForUpdate()->findOrFail($id);
        $refusal = $this->findRefusal($employee);

        if ($refusal !== null) {
            return $this->buildRefusal($refusal);
        }

        $payDate = CarbonImmutable::parse($request->validated('pay_date'));
        $run = new PayrollRun([
            'type' => PayrollRun::TYPE_OFF_CYCLE,
            'purpose' => PayrollRun::PURPOSE_FINAL_PAY,
            'pay_date' => $payDate->toDateString(),
            'month_start' => $payDate->startOfMonth()->toDateString(),
        ]);
        $run->forceFill(['prepared_by' => $request->user()->id, 'data_through' => $employee->separation_date->toDateString()])->save();
        $run->addMembers([$employee->id]);
        $run->addPreparer($request->user());

        return response()->json(['payroll_run' => PayrollRunResource::make($run->loadHeader())], Response::HTTP_CREATED);
    }

    private function findRefusal(Employee $employee): ?string
    {
        if (! $employee->isSeparated()) {
            return self::NOT_SEPARATED_MESSAGE;
        }

        if (PayrollRun::liveFinalPayFor($employee->id)->exists()) {
            return self::HAS_FINAL_PAY_MESSAGE;
        }

        $openRuns = PayrollRun::query()->editable()->whereDate('payroll_runs.pay_date', '<=', $employee->separation_date->toDateString());

        return PayrollRun::listEmployeeIdsInRuns($openRuns, [$employee->id]) === [] ? null : self::OPEN_RUNS_BEFORE_SEPARATION_MESSAGE;
    }

    private function buildRefusal(string $message): JsonResponse
    {
        return response()->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
