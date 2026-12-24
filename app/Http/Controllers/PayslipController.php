<?php

namespace App\Http\Controllers;

use App\Http\Requests\SelfServiceRequest;
use App\Http\Resources\EmployeePayslipResource;
use App\Http\Resources\PayrollPayslipResource;
use App\Jobs\GeneratePayslipPdfs;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\PayrollPayslip;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Support\EmployeeAuditTrail;
use App\Support\HrFileStore;
use App\Support\PayslipDataBuilder;
use App\Support\PayslipPdfRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class PayslipController extends Controller
{
    private const DISPOSITION_FORMAT = 'attachment; filename="%s"';

    private const MAIL_LOG_DRIVER = 'log';

    /** @return list<PayrollPayslipResource> one row per line, so a line without a payslip shows as not sent */
    public static function buildRunRows(PayrollRun $run): array
    {
        return $run->lines()
            ->with('payslip')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id')
            ->get()
            ->map(fn (PayrollRunLine $line) => new PayrollPayslipResource($line, $run))
            ->all();
    }

    public function listRunPayslips(Request $request, int $id): JsonResponse
    {
        $run = PayrollRun::findOrFail($id);
        (new EmployeeAuditTrail($request, null))->record(EmployeeAuditLog::ACTION_PAYROLL_VIEW, ['payroll_run:'.$run->id]);

        return response()->json([
            'payslips' => self::buildRunRows($run),
            'is_mail_log_only' => config('mail.default') === self::MAIL_LOG_DRIVER,
        ]);
    }

    public function generatePayslips(int $id): JsonResponse
    {
        $run = PayrollRun::findOrFail($id)->loadCount(PayrollRun::listHeaderCounts());

        if (! in_array($run->status, PayrollRun::LOCKING_STATUSES, true)) {
            throw ValidationException::withMessages(['status' => PayrollPayslip::NOT_LOCKED_MESSAGE]);
        }

        if (! $run->canGeneratePayslips()) {
            throw ValidationException::withMessages(['run' => PayrollPayslip::ALL_GENERATED_MESSAGE]);
        }

        // a duplicate of a job that is still pending is dropped by the job's uniqueness
        GeneratePayslipPdfs::dispatch($run->id);

        return response()->json(['payslips' => self::buildRunRows($run)]);
    }

    // errors arrive as JSON, so the fe reads a Blob error as JSON
    public function downloadRunPayslips(Request $request, int $id): Response
    {
        $run = PayrollRun::with('payPeriod')->findOrFail($id);
        $lines = $this->listGeneratedLines($run);

        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['run' => PayrollPayslip::NONE_GENERATED_MESSAGE]);
        }

        $payslipPages = $lines->map(fn (PayrollRunLine $line) => (new PayslipDataBuilder($line->payslip->setRelation('line', $line->setRelation('run', $run))))->build())->all();
        $pdfBytes = (new PayslipPdfRenderer)->renderPayslips($payslipPages);
        $this->recordDownloads($request, $lines);

        return response($pdfBytes, Response::HTTP_OK, [
            'Content-Type' => PayrollPayslip::FILE_MIME,
            'Content-Disposition' => sprintf(self::DISPOSITION_FORMAT, sprintf(PayrollPayslip::BATCH_FILE_NAME_FORMAT, $run->run_number)),
        ]);
    }

    public function downloadPayslip(Request $request, int $id): Response
    {
        return $this->buildAuditedDownload($request, PayrollPayslip::with('line.employee')->findOrFail($id));
    }

    public function listOwnPayslips(SelfServiceRequest $request): JsonResponse
    {
        return response()->json(['payslips' => EmployeePayslipResource::collection(PayrollPayslip::listPostedForEmployee($request->findOwnEmployee()))]);
    }

    public function downloadOwnPayslip(SelfServiceRequest $request, int $id): Response
    {
        $ownEmployeeId = $request->findOwnEmployee()->id;
        $payslip = PayrollPayslip::with('line.employee')
            ->whereHas('line', fn ($lineQuery) => $lineQuery->where('employee_id', $ownEmployeeId))
            ->whereHas('line.run', fn ($runQuery) => $runQuery->whereIn('status', PayrollRun::POSTED_STATUSES))
            ->findOrFail($id);

        return $this->buildAuditedDownload($request, $payslip);
    }

    private function buildAuditedDownload(Request $request, PayrollPayslip $payslip): Response
    {
        $employee = $payslip->line->employee;
        $response = (new HrFileStore($employee))->buildDownloadResponse($payslip);

        if ($response->getStatusCode() === Response::HTTP_OK) {
            $this->recordDownload($request, $payslip->line);
        }

        return $response;
    }

    public function listEmployeePayslips(Request $request, int $id): JsonResponse
    {
        $employee = Employee::findOrFail($id);
        $payslips = PayrollPayslip::listForEmployee($employee);
        (new EmployeeAuditTrail($request, $employee))->record(EmployeeAuditLog::ACTION_PAYROLL_VIEW, ['payslips']);

        return response()->json(['payslips' => EmployeePayslipResource::collection($payslips)]);
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, PayrollRunLine> */
    private function listGeneratedLines(PayrollRun $run)
    {
        return $run->lines()
            ->whereHas('payslip', fn ($payslipQuery) => $payslipQuery->whereNotNull('generated_at'))
            ->with(['payslip', 'items', 'employee'])
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id')
            ->get();
    }

    /** @param Collection<int, PayrollRunLine> $lines */
    private function recordDownloads(Request $request, $lines): void
    {
        DB::transaction(function () use ($request, $lines) {
            foreach ($lines as $line) {
                $this->recordDownload($request, $line);
            }
        }, PayrollRun::TRANSACTION_ATTEMPTS);
    }

    private function recordDownload(Request $request, PayrollRunLine $line): void
    {
        (new EmployeeAuditTrail($request, $line->employee))
            ->record(EmployeeAuditLog::ACTION_PAYSLIP_DOWNLOAD, ['payroll_run_line:'.$line->id]);
    }
}
