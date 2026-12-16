<?php

namespace App\Http\Controllers;

use App\Http\Resources\PayrollRunLineDetailResource;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\PayrollRunLine;
use App\Support\EmployeeAuditTrail;
use App\Support\PayrollVarianceChecker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PayrollRunLineController extends Controller
{
    public function showLine(Request $request, int $id): JsonResponse
    {
        $line = PayrollRunLine::with(['run.payPeriod', 'items'])->findOrFail($id);
        (new EmployeeAuditTrail($request, Employee::findOrFail($line->employee_id)))->record(EmployeeAuditLog::ACTION_PAYROLL_VIEW, ['payroll_run_line:'.$line->id]);

        return response()->json(['payroll_run_line' => new PayrollRunLineDetailResource($line, new PayrollVarianceChecker($line->run))]);
    }
}
