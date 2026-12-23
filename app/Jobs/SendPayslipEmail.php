<?php

namespace App\Jobs;

use App\Mail\PayslipMail;
use App\Models\PayrollPayslip;
use App\Support\PayslipDataBuilder;
use App\Support\PayslipMailer;
use App\Support\PayslipPdfRenderer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Sends one password-protected payslip; every status write is conditional on the payslip still being queued. */
class SendPayslipEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // a mail the transport accepted must never go out twice, so the queue does not retry
    public int $tries = 1;

    public function __construct(public readonly int $payslipId) {}

    public function handle(): void
    {
        $payslip = PayrollPayslip::with('line.run', 'line.employee.user')->find($this->payslipId);

        if ($payslip === null || ! $payslip->isQueued()) {
            return;
        }

        $skipReason = PayslipMailer::resolveSkipReason($payslip);

        if ($skipReason !== null) {
            $this->markDelivery($payslip->id, ['delivery_status' => PayrollPayslip::DELIVERY_SKIPPED, 'delivery_reason' => $skipReason]);

            return;
        }

        try {
            $pdfContents = (new PayslipPdfRenderer)->renderProtected((new PayslipDataBuilder($payslip))->build(), $payslip->buildPassword());
            Mail::to($payslip->line->employee->findPayslipEmail())->send(new PayslipMail($payslip, $pdfContents));
            $this->markDelivery($payslip->id, ['delivery_status' => PayrollPayslip::DELIVERY_SENT, 'sent_at' => now(), 'delivery_reason' => null]);
        } catch (Throwable $exception) {
            $this->markFailed($exception);
        }
    }

    // the worker timeout kills the process without a catch, so the queue calls this instead
    public function failed(?Throwable $exception): void
    {
        $this->markFailed($exception);
    }

    private function markFailed(?Throwable $exception): void
    {
        $this->markDelivery($this->payslipId, ['delivery_status' => PayrollPayslip::DELIVERY_FAILED, 'delivery_reason' => PayrollPayslip::SEND_FAILED_MESSAGE]);
        Log::error('Payslip email failed', ['payslip_id' => $this->payslipId, 'exception' => $exception === null ? null : $exception::class]);
    }

    /** @param array<string, mixed> $deliveryFields */
    private function markDelivery(int $payslipId, array $deliveryFields): void
    {
        PayrollPayslip::whereKey($payslipId)->where('delivery_status', PayrollPayslip::DELIVERY_QUEUED)->update($deliveryFields);
    }
}
