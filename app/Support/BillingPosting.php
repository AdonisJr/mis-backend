<?php

namespace App\Support;

use App\Http\Requests\StoreJournalEntryRequest;
use App\Models\AccountingPeriod;
use App\Models\Assessment;
use App\Models\BankDeposit;
use App\Models\CashierCloseout;
use App\Models\DisbursementVoucher;
use App\Models\GovernmentClaimLine;
use App\Models\GovernmentCollection;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Payment;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\PostingMapping;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Posts and reverses journal entries for billing events without ever blocking billing:
 * every refusal returns false and leaves the billing record unposted.
 * Never loads relations onto the passed models, so billing response bodies stay unchanged.
 */
class BillingPosting
{
    public const REASSESSED_REASON = 'Re-assessed';

    /** Set on every false return except "already posted" and "nothing to post"; reset at the start of each public call. */
    public ?string $lastFailureReason = null;

    public function __construct(private readonly User $poster) {}

    public function getPosterId(): int
    {
        return $this->poster->id;
    }

    public function postAssessment(Assessment $assessment): bool
    {
        $this->lastFailureReason = null;

        if (BigDecimal::of($assessment->gross_total)->isZero()) {
            return false;
        }

        return $this->postRecord($assessment);
    }

    public function postPayment(Payment $payment): bool
    {
        $this->lastFailureReason = null;

        return $this->postRecord($payment);
    }

    public function postCloseoutOverShort(CashierCloseout $closeout): bool
    {
        $this->lastFailureReason = null;

        if (BigDecimal::of($closeout->over_short)->isZero()) {
            return false;
        }

        return $this->postRecord($closeout);
    }

    public function postDeposit(BankDeposit $deposit): bool
    {
        $this->lastFailureReason = null;

        return $this->postRecord($deposit);
    }

    public function reverseDeposit(BankDeposit $deposit): bool
    {
        $this->lastFailureReason = null;
        $reversal = JournalEntry::buildForSource($deposit);
        $reversal->forceFill(['entry_date' => $deposit->voided_at->toDateString(), 'reversal_reason' => $deposit->void_reason]);

        return $this->reverseOriginal($reversal);
    }

    public function postCollection(GovernmentCollection $collection): bool
    {
        $this->lastFailureReason = null;

        return $this->postRecord($collection);
    }

    public function reverseCollection(GovernmentCollection $collection): bool
    {
        $this->lastFailureReason = null;
        $reversal = JournalEntry::buildForSource($collection);
        $reversal->forceFill(['entry_date' => $collection->voided_at->toDateString(), 'reversal_reason' => $collection->void_reason]);

        return $this->reverseOriginal($reversal);
    }

    public function postVoucher(DisbursementVoucher $voucher): bool
    {
        $this->lastFailureReason = null;

        return $this->postRecord($voucher);
    }

    public function reverseVoucher(DisbursementVoucher $voucher): bool
    {
        $this->lastFailureReason = null;
        $reversal = JournalEntry::buildForSource($voucher);
        $reversal->forceFill(['entry_date' => $voucher->voided_at->toDateString(), 'reversal_reason' => $voucher->void_reason]);

        return $this->reverseOriginal($reversal);
    }

    public function postPayrollRun(PayrollRun $run): bool
    {
        $this->lastFailureReason = null;

        return $this->postRecord($run);
    }

    public function postPayrollPayment(PayrollPayment $payment): bool
    {
        $this->lastFailureReason = null;

        return $this->postRecord($payment);
    }

    /**
     * Nets debit minus credit per account: a negative net flips to the credit side and a zero net is dropped.
     *
     * @param  list<array<string, mixed>>  $lineRows
     * @return list<array<string, mixed>>
     */
    public static function mergeRowsByAccount(array $lineRows): array
    {
        $netByAccount = [];

        foreach ($lineRows as $lineRow) {
            $net = BigDecimal::of($lineRow['debit'])->minus($lineRow['credit']);
            $netByAccount[$lineRow['account_id']] = ($netByAccount[$lineRow['account_id']] ?? BigDecimal::zero())->plus($net);
        }

        $mergedRows = [];

        foreach ($netByAccount as $accountId => $net) {
            if ($net->isZero()) {
                continue;
            }

            $absolute = (string) $net->abs()->toScale(2);
            $mergedRows[] = ['account_id' => $accountId, 'debit' => $net->isPositive() ? $absolute : '0.00', 'credit' => $net->isPositive() ? '0.00' : $absolute, 'memo' => null];
        }

        return $mergedRows;
    }

    /** A disallowance can be undone and made again, so only an unreversed original counts as already posted. */
    public function postDisallowance(GovernmentClaimLine $line): bool
    {
        $this->lastFailureReason = null;
        $hasLiveEntry = JournalEntry::originalsFor(JournalEntry::buildForSource($line))->whereNull('reversed_by_id')->exists();

        if ($hasLiveEntry) {
            return false;
        }

        return $this->postNewEntry($line);
    }

    public function reverseDisallowance(GovernmentClaimLine $line): bool
    {
        $this->lastFailureReason = null;
        $reversal = JournalEntry::buildForSource($line);
        $reversal->forceFill(['entry_date' => $line->disallow_undone_at->toDateString(), 'reversal_reason' => $line->disallow_undo_reason]);

        return $this->reverseOriginal($reversal);
    }

    public function reverseAssessment(Assessment $superseded): bool
    {
        $this->lastFailureReason = null;
        $reversal = JournalEntry::buildForSource($superseded);
        $reversal->forceFill(['entry_date' => $superseded->superseded_at->toDateString(), 'reversal_reason' => self::REASSESSED_REASON]);

        return $this->reverseOriginal($reversal);
    }

    public function reversePayment(Payment $payment): bool
    {
        $this->lastFailureReason = null;
        $reversal = JournalEntry::buildForSource($payment);
        $reversal->forceFill(['entry_date' => $payment->voided_at->toDateString(), 'reversal_reason' => $payment->void_reason]);

        return $this->reverseOriginal($reversal);
    }

    /** Reverses the superseded assessment's entry, then posts the replacement's; both belong to the caller's transaction. */
    public function repostAssessment(Assessment $superseded, Assessment $replacement): void
    {
        $this->reverseAssessment($superseded);
        $this->postAssessment($replacement);
    }

    private function postRecord(Assessment|Payment|CashierCloseout|BankDeposit|GovernmentCollection|GovernmentClaimLine|DisbursementVoucher|PayrollRun|PayrollPayment $record): bool
    {
        if (JournalEntry::originalsFor(JournalEntry::buildForSource($record))->exists()) {
            return false;
        }

        return $this->postNewEntry($record);
    }

    private function postNewEntry(Assessment|Payment|CashierCloseout|BankDeposit|GovernmentCollection|GovernmentClaimLine|DisbursementVoucher|PayrollRun|PayrollPayment $record): bool
    {
        if (AccountingPeriod::isClosedOn(BillingEntryBuilder::resolveEntryDate($record))) {
            return $this->recordFailure(UnpostedEventFinder::REASON_PERIOD_CLOSED);
        }

        $lineRows = $this->resolveLineRows($record);

        if ($lineRows === null) {
            return false;
        }

        try {
            DB::transaction(fn () => $this->saveAndPost($record, $lineRows), PostingMapping::TRANSACTION_ATTEMPTS);
        } catch (ValidationException) {
            // account and balance refusals leave the billing record unposted; the savepoint already dropped the draft
            return $this->recordFailure(UnpostedEventFinder::REASON_POSTING_REFUSED);
        }

        return true;
    }

    /** @return list<array<string, mixed>>|null */
    private function resolveLineRows(Assessment|Payment|CashierCloseout|BankDeposit|GovernmentCollection|GovernmentClaimLine|DisbursementVoucher|PayrollRun|PayrollPayment $record): ?array
    {
        $purposeLines = BillingEntryBuilder::buildLines($record);
        $accountsByPurpose = PostingMapping::applyRecordAccounts(PostingMapping::loadAccountsByPurpose(), $record);
        $lineRows = [];

        foreach ($purposeLines as $purposeLine) {
            $account = $accountsByPurpose->get($purposeLine['purpose']);

            if ($account === null) {
                $this->recordFailure(UnpostedEventFinder::REASON_MAPPING_MISSING);

                return null;
            }

            if ($this->isOverLimit($purposeLine)) {
                $this->recordFailure(UnpostedEventFinder::REASON_AMOUNT_OVER_LIMIT);

                return null;
            }

            $lineRows[] = ['account_id' => $account->id, 'debit' => $purposeLine['debit'], 'credit' => $purposeLine['credit'], 'memo' => null];
        }

        if (! $record instanceof PayrollRun) {
            return $lineRows;
        }

        // several payroll keys can resolve to one account (5020 holds allowances and employer shares); an entry that nets to nothing is not posted
        $mergedRows = self::mergeRowsByAccount($lineRows);

        return $mergedRows === [] ? null : $mergedRows;
    }

    /** @param  array{purpose: string, debit: string, credit: string}  $purposeLine */
    private function isOverLimit(array $purposeLine): bool
    {
        $amount = BigDecimal::of($purposeLine['debit'])->plus($purposeLine['credit']);

        return $amount->isGreaterThan(StoreJournalEntryRequest::AMOUNT_MAX);
    }

    /** @param  list<array<string, mixed>>  $lineRows */
    private function saveAndPost(Assessment|Payment|CashierCloseout|BankDeposit|GovernmentCollection|GovernmentClaimLine|DisbursementVoucher|PayrollRun|PayrollPayment $record, array $lineRows): JournalEntry
    {
        // built inside the closure so a retried transaction never re-saves a rolled-back model
        $entry = BillingEntryBuilder::buildEntry($record);
        $entry->forceFill(['created_by' => $this->poster->id])->save();
        $entry->lines()->createMany(JournalLine::buildRows($lineRows));

        return JournalPosting::post($entry, $this->poster);
    }

    private function reverseOriginal(JournalEntry $reversal): bool
    {
        $original = JournalEntry::originalsFor($reversal)->whereNull('reversed_by_id')->first();

        if ($original === null) {
            return false;
        }

        if (AccountingPeriod::isClosedOn($reversal->entry_date->toDateString())) {
            return $this->recordFailure(UnpostedEventFinder::REASON_PERIOD_CLOSED);
        }

        $reversal->forceFill(['reversal_of_id' => $original->id]);

        try {
            JournalPosting::reverse($reversal, $this->poster);
        } catch (ValidationException) {
            // account and balance refusals leave the billing record unposted; the savepoint already dropped the draft
            return $this->recordFailure(UnpostedEventFinder::REASON_POSTING_REFUSED);
        }

        return true;
    }

    private function recordFailure(string $reason): bool
    {
        $this->lastFailureReason = $reason;

        return false;
    }
}
