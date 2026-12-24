<?php

namespace App\Jobs;

use App\Models\PayrollPayslip;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Notifications\PayslipAvailableNotification;
use App\Support\PayslipGenerator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Renders the missing payslips of an approved, posted or paid run, in slices that stay under the queue's retry_after.
 * A slice ends after SLICE_SECONDS and queues the rest from the last line it handled.
 */
class GeneratePayslipPdfs implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const SLICE_SECONDS = 50;

    private const LOCK_KEY_FORMAT = 'payslips:generate:%d';

    // above the worker timeout so a crashed worker's lock still expires
    private const LOCK_SECONDS = 90;

    private const LINE_RELATIONS = ['items', 'payslip', 'employee.position', 'employee.loans', 'employee.leaveBalances.leaveType'];

    // a failed attempt is never retried by the queue: HR starts a new run with "Generate missing"
    public int $tries = 1;

    // under the database queue's retry_after (90 s), so a slow slice is never handed to a second worker
    public int $timeout = 80;

    public int $uniqueFor = 600;

    public function __construct(public readonly int $payrollRunId, public readonly int $afterLineId = 0) {}

    public function uniqueId(): string
    {
        return (string) $this->payrollRunId;
    }

    public function handle(): void
    {
        $lock = Cache::lock(sprintf(self::LOCK_KEY_FORMAT, $this->payrollRunId), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return;
        }

        try {
            $lastLineId = $this->generateSlice();
        } finally {
            $lock->release();
        }

        if ($lastLineId !== null) {
            self::dispatch($this->payrollRunId, $lastLineId);
        }
    }

    // the id of the last line handled when lines are left for another slice, else null
    private function generateSlice(): ?int
    {
        $run = PayrollRun::with('payPeriod')->find($this->payrollRunId);

        if ($run === null || ! in_array($run->status, PayrollRun::LOCKING_STATUSES, true)) {
            return null;
        }

        $startedAt = now();
        $pendingLines = $this->listPendingLines($run);
        $failures = [];
        $lastLineId = null;

        foreach ($pendingLines as $line) {
            if ($startedAt->diffInSeconds(now()) >= self::SLICE_SECONDS) {
                break;
            }

            $failure = $this->generateLine($line->setRelation('run', $run));
            $failure === null || $failures[] = $failure;
            $lastLineId = $line->id;
        }

        $failures === [] || Log::error('Payslip generation failed', ['payroll_run_id' => $run->id, 'failures' => $failures]);

        return $lastLineId === $pendingLines->last()?->id ? null : ($lastLineId ?? $this->afterLineId);
    }

    /** @return Collection<int, PayrollRunLine> */
    private function listPendingLines(PayrollRun $run)
    {
        return $run->lines()
            ->where('id', '>', $this->afterLineId)
            ->where(fn ($lineQuery) => $lineQuery
                ->whereDoesntHave('payslip')
                ->orWhereHas('payslip', fn ($payslipQuery) => $payslipQuery->whereNull('generated_at')))
            ->with(self::LINE_RELATIONS)
            ->orderBy('id')
            ->get();
    }

    /** @return array{line_id: int, reason: string}|null */
    private function generateLine(PayrollRunLine $line): ?array
    {
        try {
            $payslip = (new PayslipGenerator($line))->generate();
        } catch (Throwable $exception) {
            $this->markGenerationFailed($line);

            return ['line_id' => $line->id, 'reason' => $exception::class];
        }

        // outside the try: a notification error must never mark the generation failed
        in_array($line->run->status, PayrollRun::POSTED_STATUSES, true) && PayslipAvailableNotification::notifyEmployee($payslip);

        return null;
    }

    // a failure before the row existed (for example in the snapshot) still shows on the row as failed
    private function markGenerationFailed(PayrollRunLine $line): void
    {
        $payslip = PayrollPayslip::firstOrCreate(['payroll_run_line_id' => $line->id], ['snapshot' => null]);

        if (! $payslip->isGenerated()) {
            $payslip->forceFill(['generation_error' => PayrollPayslip::GENERATION_FAILED_MESSAGE])->save();
        }
    }
}
