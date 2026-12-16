<?php

namespace App\Http\Controllers;

use App\Http\Requests\CancelPayrollRunRequest;
use App\Http\Requests\ComputePayrollRunRequest;
use App\Http\Resources\PayrollRunResource;
use App\Models\PayrollRun;
use App\Support\PayrollRunApproval;
use App\Support\PayrollRunBuilder;
use App\Support\PayrollRunEditor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PayrollRunDecisionController extends Controller
{
    public function computeRun(ComputePayrollRunRequest $request, int $id): JsonResponse
    {
        PayrollRun::findOrFail($id);

        return $this->respond(DB::transaction(fn () => $this->computeWithinLock($request, $id), PayrollRun::TRANSACTION_ATTEMPTS));
    }

    public function approveRun(Request $request, int $id): JsonResponse
    {
        $run = PayrollRun::findOrFail($id);

        return $this->respond(DB::transaction(fn () => (new PayrollRunApproval($run, $request->user()))->approve(), PayrollRun::TRANSACTION_ATTEMPTS));
    }

    public function cancelRun(CancelPayrollRunRequest $request, int $id): JsonResponse
    {
        PayrollRun::findOrFail($id);

        return $this->respond(DB::transaction(fn () => $this->cancelWithinLock($request, $id), PayrollRun::TRANSACTION_ATTEMPTS));
    }

    private function computeWithinLock(ComputePayrollRunRequest $request, int $id): PayrollRun
    {
        $run = PayrollRun::lockForWrite($id);
        $editor = new PayrollRunEditor($run);
        $editor->assertEditable();

        if (! $request->filled('employee_id')) {
            (new PayrollRunBuilder($run))->computeAll($request->user());

            return $run;
        }

        $employeeId = (int) $request->validated('employee_id');
        $editor->assertComputed();
        $editor->assertEmployeeInRun($employeeId);
        (new PayrollRunBuilder($run))->computeEmployee($employeeId);

        return $run;
    }

    private function cancelWithinLock(CancelPayrollRunRequest $request, int $id): PayrollRun
    {
        $run = PayrollRun::lockForWrite($id);
        (new PayrollRunEditor($run))->assertEditable();
        $run->forceFill([
            'status' => PayrollRun::STATUS_CANCELLED,
            'cancelled_by' => $request->user()->id,
            'cancelled_at' => now(),
            'cancel_reason' => $request->validated('reason'),
        ])->save();

        return $run;
    }

    // the action routes answer with the header only; the line table is read from the detail route
    private function respond(PayrollRun $run): JsonResponse
    {
        return response()->json(['payroll_run' => PayrollRunResource::make($run->loadHeader())]);
    }
}
