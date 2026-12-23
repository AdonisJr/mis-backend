<?php

namespace App\Http\Controllers;

use App\Http\Requests\RecordPayrollLinePaymentRequest;
use App\Http\Requests\RecordPayrollRunPaymentRequest;
use App\Http\Resources\PayrollRunResource;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Support\PayrollPaymentRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class PayrollPaymentController extends Controller
{
    private const PAYMENT_FIELDS = ['payment_date', 'bank_account_id', 'bank_reference'];

    public function recordRunPayment(RecordPayrollRunPaymentRequest $request, int $id): JsonResponse
    {
        return $this->savePayment($request, $id);
    }

    public function recordLinePayment(RecordPayrollLinePaymentRequest $request, int $id): JsonResponse
    {
        return $this->savePayment($request, $id);
    }

    // the line request is the run request plus line_ids, so a whole-run payment never sees line_ids
    private function savePayment(RecordPayrollRunPaymentRequest $request, int $id): JsonResponse
    {
        $run = PayrollRun::findOrFail($id);
        $lineIds = $request->validated('line_ids');
        $lineIds = $lineIds === null ? null : array_map('intval', $lineIds);
        $recordedRun = DB::transaction(
            fn () => (new PayrollPaymentRecorder($run, $request->user()))->record(new PayrollPayment($request->safe()->only(self::PAYMENT_FIELDS)), $lineIds),
            PayrollRun::TRANSACTION_ATTEMPTS,
        );

        return response()->json(['payroll_run' => PayrollRunResource::make($recordedRun->loadHeader())], Response::HTTP_CREATED);
    }
}
