<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePayrollExclusionRequest;
use App\Http\Resources\PayrollRunResource;
use App\Models\PayrollRun;
use App\Models\PayrollRunMember;
use App\Support\PayrollRunEditor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class PayrollExclusionController extends Controller
{
    public function createExclusion(StorePayrollExclusionRequest $request, int $id): JsonResponse
    {
        PayrollRun::findOrFail($id);
        $run = DB::transaction(fn () => $this->createWithinLock($request, $id), PayrollRun::TRANSACTION_ATTEMPTS);

        return response()->json(['payroll_run' => PayrollRunResource::make($run->loadHeader())], HttpResponse::HTTP_CREATED);
    }

    public function deleteExclusion(Request $request, int $id): Response
    {
        $member = PayrollRunMember::where('is_excluded', true)->findOrFail($id);
        DB::transaction(fn () => $this->deleteWithinLock($request, $member), PayrollRun::TRANSACTION_ATTEMPTS);

        return response()->noContent();
    }

    // an exclusion keeps the employee's adjustments; they apply again when the employee is included
    private function createWithinLock(StorePayrollExclusionRequest $request, int $id): PayrollRun
    {
        $run = PayrollRun::lockForWrite($id);
        $editor = new PayrollRunEditor($run);
        $editor->assertEditable();
        $employeeId = (int) $request->validated('employee_id');
        $editor->assertEmployeeInRun($employeeId);
        $editor->recordPreparer($request->user());
        $run->members()->updateOrCreate(
            ['employee_id' => $employeeId],
            ['is_excluded' => true, 'exclusion_reason' => $request->validated('reason'), 'excluded_by' => $request->user()->id],
        );
        $editor->removeEmployee($employeeId);

        return $run;
    }

    private function deleteWithinLock(Request $request, PayrollRunMember $member): void
    {
        $run = PayrollRun::lockForWrite($member->payroll_run_id);
        $editor = new PayrollRunEditor($run);
        $editor->assertEditable();
        $editor->recordPreparer($request->user());
        $this->clearExclusion($run, $member);
        $editor->refreshEmployee($member->employee_id);
    }

    // a regular run keeps only the excluded employees as rows; an off-cycle run keeps every picked employee
    private function clearExclusion(PayrollRun $run, PayrollRunMember $member): void
    {
        if ($run->isRegular()) {
            $member->delete();

            return;
        }

        $member->forceFill(['is_excluded' => false, 'exclusion_reason' => null, 'excluded_by' => null])->save();
    }
}
