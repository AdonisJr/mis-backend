<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePayrollAdjustmentRequest;
use App\Http\Requests\UpdatePayrollAdjustmentRequest;
use App\Http\Resources\PayrollAdjustmentResource;
use App\Models\PayrollRun;
use App\Models\PayrollRunAdjustment;
use App\Support\PayrollRunEditor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class PayrollAdjustmentController extends Controller
{
    private const RELATIONS = ['employee.department', 'payItemType', 'creator', 'updater'];

    public function createAdjustment(StorePayrollAdjustmentRequest $request, int $id): JsonResponse
    {
        PayrollRun::findOrFail($id);
        $adjustment = DB::transaction(fn () => $this->createWithinLock($request, $id), PayrollRun::TRANSACTION_ATTEMPTS);

        return response()->json(['adjustment' => PayrollAdjustmentResource::make($adjustment->load(self::RELATIONS))], HttpResponse::HTTP_CREATED);
    }

    public function updateAdjustment(UpdatePayrollAdjustmentRequest $request, int $id): JsonResponse
    {
        $adjustment = PayrollRunAdjustment::findOrFail($id);
        $adjustment = DB::transaction(fn () => $this->updateWithinLock($request, $adjustment), PayrollRun::TRANSACTION_ATTEMPTS);

        return response()->json(['adjustment' => PayrollAdjustmentResource::make($adjustment->load(self::RELATIONS))]);
    }

    public function deleteAdjustment(Request $request, int $id): Response
    {
        $adjustment = PayrollRunAdjustment::findOrFail($id);
        DB::transaction(fn () => $this->deleteWithinLock($request, $adjustment), PayrollRun::TRANSACTION_ATTEMPTS);

        return response()->noContent();
    }

    // only a new adjustment needs the employee in the run: a kept one of an excluded employee can still be edited or removed
    private function createWithinLock(StorePayrollAdjustmentRequest $request, int $id): PayrollRunAdjustment
    {
        $run = PayrollRun::lockForWrite($id);
        $editor = new PayrollRunEditor($run);
        $editor->assertEditable();
        $employeeId = (int) $request->validated('employee_id');
        $editor->assertEmployeeInRun($employeeId);
        $editor->recordPreparer($request->user());
        $adjustment = $run->adjustments()->make($request->validated());
        $adjustment->forceFill(['created_by' => $request->user()->id])->save();
        $editor->refreshEmployee($employeeId);

        return $adjustment;
    }

    private function updateWithinLock(UpdatePayrollAdjustmentRequest $request, PayrollRunAdjustment $adjustment): PayrollRunAdjustment
    {
        $run = PayrollRun::lockForWrite($adjustment->payroll_run_id);
        $editor = new PayrollRunEditor($run);
        $editor->assertEditable();
        $editor->recordPreparer($request->user());
        $adjustment = PayrollRunAdjustment::lockForUpdate()->findOrFail($adjustment->id);
        $adjustment->fill($request->validated())->forceFill(['updated_by' => $request->user()->id])->save();
        $editor->refreshEmployee($adjustment->employee_id);

        return $adjustment;
    }

    private function deleteWithinLock(Request $request, PayrollRunAdjustment $adjustment): void
    {
        $run = PayrollRun::lockForWrite($adjustment->payroll_run_id);
        $editor = new PayrollRunEditor($run);
        $editor->assertEditable();
        $editor->recordPreparer($request->user());
        $adjustment->delete();
        $editor->refreshEmployee($adjustment->employee_id);
    }
}
