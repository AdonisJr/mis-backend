<?php

namespace App\Http\Controllers;

use App\Http\Requests\SendPayslipEmailsRequest;
use App\Http\Resources\PayrollPayslipResource;
use App\Jobs\SendPayslipEmail;
use App\Models\PayrollPayslip;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Support\PayslipMailer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PayslipEmailController extends Controller
{
    public function sendRunEmails(SendPayslipEmailsRequest $request, int $id): JsonResponse
    {
        $run = PayrollRun::findOrFail($id);
        $queuedIds = DB::transaction(fn () => (new PayslipMailer($request))->queueRun($run, $request->validated('scope')), PayrollPayslip::TRANSACTION_ATTEMPTS);
        $this->dispatchEmails($queuedIds);

        return response()->json(['payslips' => PayslipController::buildRunRows($run)]);
    }

    public function resendEmail(Request $request, int $id): JsonResponse
    {
        $payslip = PayrollPayslip::with('line')->findOrFail($id);
        $queuedIds = DB::transaction(fn () => (new PayslipMailer($request))->queueOne($payslip), PayrollPayslip::TRANSACTION_ATTEMPTS);
        $this->dispatchEmails($queuedIds);
        $line = PayrollRunLine::with('payslip', 'run')->findOrFail($payslip->payroll_run_line_id);

        return response()->json(['payslip' => new PayrollPayslipResource($line, $line->run)]);
    }

    /** @param list<int> $payslipIds */
    private function dispatchEmails(array $payslipIds): void
    {
        foreach ($payslipIds as $payslipId) {
            SendPayslipEmail::dispatch($payslipId);
        }
    }
}
