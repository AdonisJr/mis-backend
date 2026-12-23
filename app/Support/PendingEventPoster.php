<?php

namespace App\Support;

use App\Models\BankDeposit;
use App\Models\CashierCloseout;
use App\Models\DisbursementVoucher;
use App\Models\GovernmentClaim;
use App\Models\GovernmentClaimLine;
use App\Models\GovernmentCollection;
use App\Models\Payment;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\PostingMapping;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Post pending: posts every unposted billing event, one transaction per event so a failure never undoes the others. */
class PendingEventPoster
{
    public const OUTCOME_POSTED = 'posted';

    public const OUTCOME_FAILED = 'failed';

    public const OUTCOME_SKIPPED = 'skipped';

    /** Why the last postEvent call ended as failed; null otherwise. */
    public ?string $lastFailureReason = null;

    private readonly UnpostedEventFinder $eventFinder;

    private readonly BillingPosting $billingPosting;

    private readonly PayrollRunPosting $payrollRunPosting;

    public function __construct(User $poster)
    {
        $this->eventFinder = new UnpostedEventFinder;
        $this->billingPosting = new BillingPosting($poster);
        $this->payrollRunPosting = new PayrollRunPosting($this->billingPosting);
    }

    /** @return array{posted_count: int, failed_count: int, skipped_count: int, failures: Collection<int, array{type: string, date: string, record: Model, reason: string}>} */
    public function postAll(): array
    {
        $postedCount = 0;
        $skippedCount = 0;
        $failedKeys = collect();
        $failureReasons = [];

        foreach ($this->eventFinder->listEventKeys() as $eventKey) {
            if ($this->eventFinder->isInClosedMonth($eventKey['date'])) {
                $skippedCount++;

                continue;
            }

            $outcome = $this->postEvent($eventKey);
            $postedCount += $outcome === self::OUTCOME_POSTED ? 1 : 0;

            if ($outcome === self::OUTCOME_FAILED) {
                $failedKeys->push($eventKey);
                $failureReasons[] = $this->lastFailureReason;
            }
        }

        return [
            'posted_count' => $postedCount,
            'failed_count' => $failedKeys->count(),
            'skipped_count' => $skippedCount,
            'failures' => $this->attachFailureReasons($failedKeys, $failureReasons),
        ];
    }

    /** @param  array{type: string, id: int, date: string}  $eventKey */
    public function postEvent(array $eventKey): string
    {
        $this->lastFailureReason = null;

        try {
            return DB::transaction(fn () => $this->postWithinLock($eventKey), PostingMapping::TRANSACTION_ATTEMPTS);
        } catch (Throwable) {
            // not logged: the failures list in the response is the record, and the loop must keep going
            $this->lastFailureReason = UnpostedEventFinder::REASON_UNEXPECTED_ERROR;

            return self::OUTCOME_FAILED;
        }
    }

    /** @param  array{type: string, id: int, date: string}  $eventKey */
    private function postWithinLock(array $eventKey): string
    {
        $this->lockSourceRows($eventKey);

        if (! $this->eventFinder->isStillPending($eventKey)) {
            return self::OUTCOME_SKIPPED;
        }

        if ($this->dispatchPost($eventKey['type'], $this->eventFinder->loadRecord($eventKey))) {
            return self::OUTCOME_POSTED;
        }

        $this->lastFailureReason = $this->billingPosting->lastFailureReason ?? UnpostedEventFinder::REASON_NOT_POSTED;

        return self::OUTCOME_FAILED;
    }

    /** @param  array{type: string, id: int, date: string}  $eventKey */
    private function lockSourceRows(array $eventKey): void
    {
        $modelClass = UnpostedEventFinder::MODEL_BY_TYPE[$eventKey['type']];

        if (in_array($modelClass, [CashierCloseout::class, BankDeposit::class, DisbursementVoucher::class], true)) {
            $modelClass::whereKey($eventKey['id'])->lockForUpdate()->first();

            return;
        }

        if (in_array($modelClass, [GovernmentCollection::class, GovernmentClaimLine::class], true)) {
            $this->lockGovernmentRows($modelClass, $eventKey['id']);

            return;
        }

        if (in_array($modelClass, [PayrollRun::class, PayrollPayment::class], true)) {
            $this->lockPayrollRows($modelClass, $eventKey['id']);

            return;
        }

        // read unlocked, then lock student -> payment, the order PaymentController::recordWithinLock takes
        $studentId = $modelClass::whereKey($eventKey['id'])->value('student_id');
        Student::whereKey($studentId)->lockForUpdate()->first();

        if ($modelClass === Payment::class) {
            Payment::whereKey($eventKey['id'])->lockForUpdate()->first();
        }
    }

    /** The run row first, then the payment: the order a payment write takes. */
    private function lockPayrollRows(string $modelClass, int $recordId): void
    {
        if ($modelClass === PayrollRun::class) {
            PayrollRun::lockForWrite($recordId);

            return;
        }

        PayrollRun::lockForWrite((int) PayrollPayment::whereKey($recordId)->value('payroll_run_id'));
        PayrollPayment::whereKey($recordId)->lockForUpdate()->first();
    }

    /** Claim row first, then the record: the order every claim write takes. */
    private function lockGovernmentRows(string $modelClass, int $recordId): void
    {
        $claimId = $modelClass::whereKey($recordId)->value('government_claim_id');
        GovernmentClaim::whereKey($claimId)->lockForUpdate()->first();
        $modelClass::whereKey($recordId)->lockForUpdate()->first();
    }

    private function dispatchPost(string $type, Model $record): bool
    {
        return match ($type) {
            UnpostedEventFinder::TYPE_ASSESSMENT => $this->billingPosting->postAssessment($record),
            UnpostedEventFinder::TYPE_PAYMENT => $this->billingPosting->postPayment($record),
            UnpostedEventFinder::TYPE_PAYMENT_VOID => $this->billingPosting->reversePayment($record),
            UnpostedEventFinder::TYPE_ASSESSMENT_REVERSAL => $this->billingPosting->reverseAssessment($record),
            UnpostedEventFinder::TYPE_CLOSEOUT_OVER_SHORT => $this->billingPosting->postCloseoutOverShort($record),
            UnpostedEventFinder::TYPE_BANK_DEPOSIT => $this->billingPosting->postDeposit($record),
            UnpostedEventFinder::TYPE_BANK_DEPOSIT_VOID => $this->billingPosting->reverseDeposit($record),
            UnpostedEventFinder::TYPE_GOVERNMENT_COLLECTION => $this->billingPosting->postCollection($record),
            UnpostedEventFinder::TYPE_GOVERNMENT_COLLECTION_VOID => $this->billingPosting->reverseCollection($record),
            UnpostedEventFinder::TYPE_GOVERNMENT_DISALLOWANCE => $this->billingPosting->postDisallowance($record),
            UnpostedEventFinder::TYPE_GOVERNMENT_DISALLOWANCE_UNDO => $this->billingPosting->reverseDisallowance($record),
            UnpostedEventFinder::TYPE_DISBURSEMENT_VOUCHER => $this->billingPosting->postVoucher($record),
            UnpostedEventFinder::TYPE_DISBURSEMENT_VOUCHER_VOID => $this->billingPosting->reverseVoucher($record),
            UnpostedEventFinder::TYPE_PAYROLL_RUN => $this->payrollRunPosting->post($record),
            UnpostedEventFinder::TYPE_PAYROLL_PAYMENT => $this->billingPosting->postPayrollPayment($record),
        };
    }

    /**
     * @param  Collection<int, array{type: string, id: int, date: string}>  $failedKeys
     * @param  list<string|null>  $failureReasons
     * @return Collection<int, array{type: string, date: string, record: Model, reason: string}>
     */
    private function attachFailureReasons(Collection $failedKeys, array $failureReasons): Collection
    {
        return $this->eventFinder->hydrateEvents($failedKeys)
            ->map(fn (array $event, int $index) => [...$event, 'reason' => $failureReasons[$index]])
            ->values();
    }
}
