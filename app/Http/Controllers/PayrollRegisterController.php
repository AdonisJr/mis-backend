<?php

namespace App\Http\Controllers;

use App\Http\Resources\PayrollRegisterResource;
use App\Models\EmployeeAuditLog;
use App\Models\PayrollRun;
use App\Support\EmployeeAuditTrail;
use App\Support\PayrollRegisterBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PayrollRegisterController extends Controller
{
    public function showRegister(Request $request, int $id): JsonResponse
    {
        $run = PayrollRun::findOrFail($id)->loadHeader();
        (new EmployeeAuditTrail($request, null))->record(EmployeeAuditLog::ACTION_PAYROLL_VIEW, ['payroll_register:'.$run->id]);

        return response()->json(['payroll_register' => new PayrollRegisterResource((new PayrollRegisterBuilder($run))->build(), $run)]);
    }
}
