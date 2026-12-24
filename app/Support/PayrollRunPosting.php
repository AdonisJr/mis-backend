<?php

namespace App\Support;

use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanPayment;
use App\Models\JournalEntry;
use App\Models\PayPeriod;
use App\Models\PayrollPayslip;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Notifications\PayslipAvailableNotification;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Posts an approved payroll run: one journal entry, the status change and the loan reductions in one savepoint.
 * A mapping, period or loan refusal leaves the run approved, so approval never fails because of posting.
 * The caller holds the run lock and an open transaction.
 */
class PayrollRunPosting
{
    public function __construct(private readonly BillingPosting $billingPosting) {}

    public function post(PayrollRun $run): bool
    {
        $this->billingPosting->lastFailureReason = null;

        if ($run->status !== PayrollRun::STATUS_APPROVED) {
            return false;
        }

        $run->loadMissing('lines.items');
        $this->lockPeriodWhenPaidAtPosting($run);
        $loans = $this->lockLoans($run);

        try {
            $isPosted = DB::transaction(fn () => $this->postWithinSavepoint($run, $loans), PayrollRun::TRANSACTION_ATTEMPTS);
            $isPosted && $this->notifyGeneratedPayslips($run);

            return $isPosted;
        } catch (InvalidArgumentException) {
            // the savepoint dropped the entry and every loan payment; the run stays approved
            $this->billingPosting->lastFailureReason = UnpostedEventFinder::REASON_LOAN_REFUSED;
            $run->refresh();

            return false;
        }
    }

    // payslips generated while the run was only approved are announced once the run is posted
    private function notifyGeneratedPayslips(PayrollRun $run): void
    {
        $run->payslips()->whereNotNull('payroll_payslips.generated_at')->with('line.employee.user', 'line.run')->get()
            ->each(fn (PayrollPayslip $payslip) => PayslipAvailableNotification::notifyEmployee($payslip));
    }

    // a run with no payable line is marked paid right after posting, which locks the period: lock it before the loans
    private function lockPeriodWhenPaidAtPosting(PayrollRun $run): void
    {
        $hasPayableLine = $run->lines->contains(fn ($line) => BigDecimal::of($line->net_pay)->isPositive());

        if (! $hasPayableLine && $run->isRegular()) {
            PayPeriod::lockForUpdate()->findOrFail($run->pay_period_id);
        }
    }

    /** @return Collection<int, EmployeeLoan> */
    private function lockLoans(PayrollRun $run): Collection
    {
        $loanIds = $this->listLoanItems($run)->pluck('employee_loan_id')->unique()->values();

        return EmployeeLoan::whereIn('id', $loanIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /**
     * @param  Collection<int, EmployeeLoan>  $loans
     */
    private function postWithinSavepoint(PayrollRun $run, Collection $loans): bool
    {
        $hasEntry = BillingEntryBuilder::buildLines($run) !== [];

        if ($hasEntry && ! $this->billingPosting->postPayrollRun($run) && $this->billingPosting->lastFailureReason !== null) {
            return false;
        }

        $journalEntryId = $hasEntry ? JournalEntry::originalsFor(JournalEntry::buildForSource($run))->value('id') : null;
        $run->forceFill(['status' => PayrollRun::STATUS_POSTED, 'posted_at' => now(), 'journal_entry_id' => $journalEntryId])->save();
        $this->reduceLoans($run, $loans);

        if (! $run->hasUnpaidLines()) {
            $run->markPaid();
        }

        return true;
    }

    /**
     * @param  Collection<int, EmployeeLoan>  $loans
     */
    private function reduceLoans(PayrollRun $run, Collection $loans): void
    {
        foreach ($this->listLoanItems($run) as $item) {
            if (! BigDecimal::of($item->amount)->isPositive()) {
                continue;
            }

            $loans->get($item->employee_loan_id)->recordPayment($this->buildLoanPayment($run, $item));
        }
    }

    private function buildLoanPayment(PayrollRun $run, PayrollRunItem $item): EmployeeLoanPayment
    {
        return new EmployeeLoanPayment([
            'amount' => $item->amount,
            'source' => EmployeeLoanPayment::SOURCE_PAYROLL,
            'pay_period_id' => $run->pay_period_id,
            'payroll_reference' => $run->run_number,
            'paid_on' => $run->pay_date->toDateString(),
            'recorded_by_user_id' => $this->billingPosting->getPosterId(),
        ]);
    }

    /** @return Collection<int, PayrollRunItem> */
    private function listLoanItems(PayrollRun $run): Collection
    {
        return $run->lines->flatMap(fn ($line) => $line->items)
            ->filter(fn (PayrollRunItem $item) => $item->employee_loan_id !== null)
            ->sortBy([['employee_loan_id', 'asc'], ['id', 'asc']])
            ->values();
    }
}
