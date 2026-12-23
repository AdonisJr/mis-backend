<?php

namespace App\Support;

use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Records one payment batch of a posted run: marks the paid lines, closes the run when none is left, then posts the batch entry.
 * Runs inside the caller's transaction. A failed posting never undoes the payment: the event stays in Post pending.
 */
class PayrollPaymentRecorder
{
    public const NOT_POSTED_MESSAGE = 'Only a posted payroll run can record a payment.';

    public const BEFORE_PAY_DATE_MESSAGE = 'The payment date cannot be before the pay date.';

    public const LINES_UNAVAILABLE_MESSAGE = 'A selected employee is not in this payroll run, has no net pay, or is already paid.';

    public function __construct(private readonly PayrollRun $run, private readonly User $recorder) {}

    /** @param  list<int>|null  $lineIds  null pays every unpaid payable line */
    public function record(PayrollPayment $payment, ?array $lineIds): PayrollRun
    {
        $run = PayrollRun::lockForWrite($this->run->id);
        $this->rejectUnpayable($run, $payment);
        $paidLines = $this->lockPaidLines($run, $lineIds);
        $payment->forceFill(['payroll_run_id' => $run->id, 'scope' => $lineIds === null ? PayrollPayment::SCOPE_RUN : PayrollPayment::SCOPE_LINES, 'recorded_by' => $this->recorder->id]);
        $this->savePayment($payment, $paidLines);

        if (! $run->hasUnpaidLines()) {
            $run->markPaid();
        }

        (new BillingPosting($this->recorder))->postPayrollPayment($payment->setRelation('run', $run)->loadMissing('bankAccount'));

        return $run;
    }

    private function rejectUnpayable(PayrollRun $run, PayrollPayment $payment): void
    {
        if (! $run->isPosted()) {
            throw ValidationException::withMessages(['status' => self::NOT_POSTED_MESSAGE]);
        }

        if ($payment->payment_date->toDateString() < $run->pay_date->toDateString()) {
            throw ValidationException::withMessages(['payment_date' => self::BEFORE_PAY_DATE_MESSAGE]);
        }
    }

    /**
     * @param  list<int>|null  $lineIds
     * @return Collection<int, PayrollRunLine>
     */
    private function lockPaidLines(PayrollRun $run, ?array $lineIds): Collection
    {
        $paidLines = $run->lines()->unpaidPayable()
            ->when($lineIds !== null, fn ($query) => $query->whereIn('id', $lineIds))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($paidLines->isEmpty() || ($lineIds !== null && $paidLines->count() !== count($lineIds))) {
            throw ValidationException::withMessages(['line_ids' => self::LINES_UNAVAILABLE_MESSAGE]);
        }

        return $paidLines;
    }

    /** @param  Collection<int, PayrollRunLine>  $paidLines */
    private function savePayment(PayrollPayment $payment, Collection $paidLines): void
    {
        $netTotal = $paidLines->reduce(fn (BigDecimal $total, PayrollRunLine $line) => $total->plus($line->net_pay), BigDecimal::zero());
        $payment->forceFill(['line_count' => $paidLines->count(), 'amount' => AccountBalanceCalculator::formatAmount($netTotal)])->save();
        PayrollRunLine::whereIn('id', $paidLines->pluck('id'))->update(['payroll_payment_id' => $payment->id, 'paid_on' => $payment->payment_date->toDateString()]);
    }
}
