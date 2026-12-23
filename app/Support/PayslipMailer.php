<?php

namespace App\Support;

use App\Models\EmployeeAuditLog;
use App\Models\PayrollPayslip;
use App\Models\PayrollRun;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Queues payslip emails: skips a line with no recipient or password, marks the others queued and writes one audit row each.
 * Runs inside the caller's transaction; the caller dispatches the jobs after the commit.
 */
class PayslipMailer
{
    public function __construct(private readonly Request $request) {}

    // null when the payslip can be emailed; the job asks again at send time
    public static function resolveSkipReason(PayrollPayslip $payslip): ?string
    {
        $employee = $payslip->line->employee;

        if (blank($employee->findPayslipEmail())) {
            return PayrollPayslip::SKIP_NO_EMAIL_MESSAGE;
        }

        return $payslip->buildPassword() === null ? PayrollPayslip::SKIP_NO_BIRTH_DATE_MESSAGE : null;
    }

    /** @return list<int> the ids of the payslips to dispatch */
    public function queueRun(PayrollRun $run, string $scope): array
    {
        $lockedRun = PayrollRun::lockForWrite($run->id);
        $this->assertEmailable($lockedRun);
        $payslips = PayrollPayslip::query()
            ->whereHas('line', fn ($lineQuery) => $lineQuery->where('payroll_run_id', $lockedRun->id))
            ->whereNotNull('generated_at')
            ->whereIn('delivery_status', PayrollPayslip::STATUSES_BY_EMAIL_SCOPE[$scope])
            ->with('line.employee.user', 'line.run')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($payslips->isEmpty()) {
            throw ValidationException::withMessages(['run' => PayrollPayslip::NONE_TO_EMAIL_MESSAGE]);
        }

        return $payslips->filter(fn (PayrollPayslip $payslip) => $this->queuePayslip($payslip))->pluck('id')->values()->all();
    }

    /** @return list<int> the id to dispatch, empty when the payslip was skipped */
    public function queueOne(PayrollPayslip $payslip): array
    {
        $lockedRun = PayrollRun::lockForWrite($payslip->line->payroll_run_id);
        $this->assertEmailable($lockedRun);
        $lockedPayslip = PayrollPayslip::with('line.employee.user', 'line.run')->lockForUpdate()->findOrFail($payslip->id);

        if (! $lockedPayslip->isGenerated()) {
            throw ValidationException::withMessages(['payslip' => PayrollPayslip::NOT_GENERATED_MESSAGE]);
        }

        if ($lockedPayslip->isQueued()) {
            throw ValidationException::withMessages(['delivery_status' => PayrollPayslip::ALREADY_QUEUED_MESSAGE]);
        }

        return $this->queuePayslip($lockedPayslip) ? [$lockedPayslip->id] : [];
    }

    private function assertEmailable(PayrollRun $run): void
    {
        if (! in_array($run->status, PayrollRun::POSTED_STATUSES, true)) {
            throw ValidationException::withMessages(['status' => PayrollPayslip::NOT_POSTED_MESSAGE]);
        }
    }

    private function queuePayslip(PayrollPayslip $payslip): bool
    {
        $skipReason = self::resolveSkipReason($payslip);

        if ($skipReason !== null) {
            $payslip->forceFill(['delivery_status' => PayrollPayslip::DELIVERY_SKIPPED, 'delivery_reason' => $skipReason])->save();

            return false;
        }

        $payslip->forceFill([
            'delivery_status' => PayrollPayslip::DELIVERY_QUEUED,
            'queued_at' => now(),
            'delivery_reason' => null,
            'attempt_count' => $payslip->attempt_count + 1,
        ])->save();
        (new EmployeeAuditTrail($this->request, $payslip->line->employee))
            ->record(EmployeeAuditLog::ACTION_PAYSLIP_EMAIL, ['payroll_run_line:'.$payslip->payroll_run_line_id]);

        return true;
    }
}
