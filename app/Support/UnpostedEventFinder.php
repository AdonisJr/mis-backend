<?php

namespace App\Support;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Assessment;
use App\Models\BankDeposit;
use App\Models\CashierCloseout;
use App\Models\DisbursementVoucher;
use App\Models\GovernmentClaimLine;
use App\Models\GovernmentCollection;
use App\Models\Payment;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\PostingMapping;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Derives the billing events that have no journal entry yet, oldest first, with the reason each is still pending. */
class UnpostedEventFinder
{
    public const TYPE_ASSESSMENT = 'assessment';

    public const TYPE_PAYMENT = 'payment';

    public const TYPE_PAYMENT_VOID = 'payment_void';

    public const TYPE_ASSESSMENT_REVERSAL = 'assessment_reversal';

    public const TYPE_CLOSEOUT_OVER_SHORT = 'closeout_over_short';

    public const TYPE_BANK_DEPOSIT = 'bank_deposit';

    public const TYPE_BANK_DEPOSIT_VOID = 'bank_deposit_void';

    public const TYPE_GOVERNMENT_COLLECTION = 'government_collection';

    public const TYPE_GOVERNMENT_COLLECTION_VOID = 'government_collection_void';

    public const TYPE_GOVERNMENT_DISALLOWANCE = 'government_disallowance';

    public const TYPE_GOVERNMENT_DISALLOWANCE_UNDO = 'government_disallowance_undo';

    public const TYPE_DISBURSEMENT_VOUCHER = 'disbursement_voucher';

    public const TYPE_DISBURSEMENT_VOUCHER_VOID = 'disbursement_voucher_void';

    public const TYPE_PAYROLL_RUN = 'payroll_run';

    public const TYPE_PAYROLL_PAYMENT = 'payroll_payment';

    public const TYPE_ORDER = [
        self::TYPE_ASSESSMENT,
        self::TYPE_PAYMENT,
        self::TYPE_PAYMENT_VOID,
        self::TYPE_ASSESSMENT_REVERSAL,
        self::TYPE_CLOSEOUT_OVER_SHORT,
        self::TYPE_BANK_DEPOSIT,
        self::TYPE_BANK_DEPOSIT_VOID,
        self::TYPE_GOVERNMENT_COLLECTION,
        self::TYPE_GOVERNMENT_COLLECTION_VOID,
        self::TYPE_GOVERNMENT_DISALLOWANCE,
        self::TYPE_GOVERNMENT_DISALLOWANCE_UNDO,
        self::TYPE_DISBURSEMENT_VOUCHER,
        self::TYPE_DISBURSEMENT_VOUCHER_VOID,
        self::TYPE_PAYROLL_RUN,
        self::TYPE_PAYROLL_PAYMENT,
    ];

    public const REASON_MAPPING_MISSING = 'mapping_missing';

    public const REASON_ACCOUNT_INACTIVE = 'account_inactive';

    public const REASON_NOT_POSTED = 'not_posted';

    public const REASON_AMOUNT_OVER_LIMIT = 'amount_over_limit';

    public const REASON_POSTING_REFUSED = 'posting_refused';

    public const REASON_UNEXPECTED_ERROR = 'unexpected_error';

    public const REASON_PERIOD_CLOSED = 'period_closed';

    public const REASON_LOAN_REFUSED = 'loan_refused';

    public const REASON_MESSAGES = [
        self::REASON_MAPPING_MISSING => 'A posting purpose it needs has no account mapped.',
        self::REASON_ACCOUNT_INACTIVE => 'An account it posts to is inactive.',
        self::REASON_NOT_POSTED => 'It has not been posted yet.',
        self::REASON_AMOUNT_OVER_LIMIT => 'An amount is above the journal line limit.',
        self::REASON_POSTING_REFUSED => 'The journal refused the entry: an account is inactive or the entry does not balance.',
        self::REASON_UNEXPECTED_ERROR => 'An unexpected error stopped this event; the others were still processed.',
        self::REASON_PERIOD_CLOSED => 'Its accounting period is closed: reopen the month or post a manual adjustment.',
        self::REASON_LOAN_REFUSED => 'A loan it reduces is no longer active or its balance is below the deduction.',
    ];

    public const PER_PAGE = 15;

    public const ASSESSMENT_EVENT_RELATIONS = ['student', 'schoolYear', 'gradeLevel', 'discounts'];

    public const PAYMENT_EVENT_RELATIONS = ['student'];

    private const REVERSAL_TYPES = [
        self::TYPE_PAYMENT_VOID,
        self::TYPE_ASSESSMENT_REVERSAL,
        self::TYPE_BANK_DEPOSIT_VOID,
        self::TYPE_GOVERNMENT_COLLECTION_VOID,
        self::TYPE_GOVERNMENT_DISALLOWANCE_UNDO,
        self::TYPE_DISBURSEMENT_VOUCHER_VOID,
    ];

    private const DATE_COLUMN_BY_TYPE = [
        self::TYPE_ASSESSMENT => 'created_at',
        self::TYPE_PAYMENT => 'payment_date',
        self::TYPE_PAYMENT_VOID => 'voided_at',
        self::TYPE_ASSESSMENT_REVERSAL => 'superseded_at',
        self::TYPE_CLOSEOUT_OVER_SHORT => 'business_date',
        self::TYPE_BANK_DEPOSIT => 'deposit_date',
        self::TYPE_BANK_DEPOSIT_VOID => 'voided_at',
        self::TYPE_GOVERNMENT_COLLECTION => 'collection_date',
        self::TYPE_GOVERNMENT_COLLECTION_VOID => 'voided_at',
        self::TYPE_GOVERNMENT_DISALLOWANCE => 'disallowed_at',
        self::TYPE_GOVERNMENT_DISALLOWANCE_UNDO => 'disallow_undone_at',
        self::TYPE_DISBURSEMENT_VOUCHER => 'release_date',
        self::TYPE_DISBURSEMENT_VOUCHER_VOID => 'voided_at',
        self::TYPE_PAYROLL_RUN => 'pay_date',
        self::TYPE_PAYROLL_PAYMENT => 'payment_date',
    ];

    public const MODEL_BY_TYPE = [
        self::TYPE_ASSESSMENT => Assessment::class,
        self::TYPE_PAYMENT => Payment::class,
        self::TYPE_PAYMENT_VOID => Payment::class,
        self::TYPE_ASSESSMENT_REVERSAL => Assessment::class,
        self::TYPE_CLOSEOUT_OVER_SHORT => CashierCloseout::class,
        self::TYPE_BANK_DEPOSIT => BankDeposit::class,
        self::TYPE_BANK_DEPOSIT_VOID => BankDeposit::class,
        self::TYPE_GOVERNMENT_COLLECTION => GovernmentCollection::class,
        self::TYPE_GOVERNMENT_COLLECTION_VOID => GovernmentCollection::class,
        self::TYPE_GOVERNMENT_DISALLOWANCE => GovernmentClaimLine::class,
        self::TYPE_GOVERNMENT_DISALLOWANCE_UNDO => GovernmentClaimLine::class,
        self::TYPE_DISBURSEMENT_VOUCHER => DisbursementVoucher::class,
        self::TYPE_DISBURSEMENT_VOUCHER_VOID => DisbursementVoucher::class,
        self::TYPE_PAYROLL_RUN => PayrollRun::class,
        self::TYPE_PAYROLL_PAYMENT => PayrollPayment::class,
    ];

    public const RELATIONS_BY_MODEL = [
        Assessment::class => self::ASSESSMENT_EVENT_RELATIONS,
        Payment::class => self::PAYMENT_EVENT_RELATIONS,
        CashierCloseout::class => ['cashier'],
        BankDeposit::class => ['bankAccount'],
        GovernmentCollection::class => ['bankAccount', 'claim'],
        GovernmentClaimLine::class => ['student', 'claim'],
        DisbursementVoucher::class => ['payee', 'sourceAccount', 'lines.account'],
        PayrollRun::class => ['lines.items'],
        PayrollPayment::class => ['run', 'bankAccount'],
    ];

    /** @var Collection<string, Account|null> */
    private readonly Collection $accountsByPurpose;

    /** @var Collection<int, string> */
    private readonly Collection $closedMonthKeys;

    public function __construct()
    {
        $this->accountsByPurpose = PostingMapping::loadAccountsByPurpose();
        $this->closedMonthKeys = AccountingPeriod::listClosedMonthKeys();
    }

    public function isInClosedMonth(string $date): bool
    {
        return $this->closedMonthKeys->contains(CarbonImmutable::parse($date)->format(AccountingPeriod::MONTH_KEY_FORMAT));
    }

    /** @return Collection<int, array{type: string, id: int, date: string}> */
    public function listEventKeys(): Collection
    {
        return collect(self::TYPE_ORDER)
            ->flatMap(fn (string $type) => $this->listEventKeysOfType($type))
            ->sort(fn (array $first, array $second) => $this->buildSortKey($first) <=> $this->buildSortKey($second))
            ->values();
    }

    public function paginate(int $page): LengthAwarePaginatorContract
    {
        $eventKeys = $this->listEventKeys();
        $pageKeys = $eventKeys->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->values();

        return new LengthAwarePaginator($this->hydrateEvents($pageKeys), $eventKeys->count(), self::PER_PAGE, $page);
    }

    /**
     * One query per record kind, whatever the number of events.
     *
     * @param  Collection<int, array{type: string, id: int, date: string}>  $eventKeys
     * @return Collection<int, array{type: string, date: string, record: Model, reason: string}>
     */
    public function hydrateEvents(Collection $eventKeys): Collection
    {
        $recordsByModel = $eventKeys
            ->groupBy(fn (array $eventKey) => self::MODEL_BY_TYPE[$eventKey['type']])
            ->map(fn (Collection $modelKeys, string $modelClass) => $modelClass::whereIn('id', $modelKeys->pluck('id'))->with(self::RELATIONS_BY_MODEL[$modelClass])->get()->keyBy('id'));

        return $eventKeys->map(fn (array $eventKey) => $this->buildEvent($eventKey, $recordsByModel[self::MODEL_BY_TYPE[$eventKey['type']]]->get($eventKey['id'])))->values();
    }

    /** Single reload for the locked re-check inside the poster's transaction. */
    public function loadRecord(array $eventKey): Model
    {
        $modelClass = self::MODEL_BY_TYPE[$eventKey['type']];

        return $modelClass::with(self::RELATIONS_BY_MODEL[$modelClass])->findOrFail($eventKey['id']);
    }

    public function isStillPending(array $eventKey): bool
    {
        return $this->buildPendingQuery($eventKey['type'])->whereKey($eventKey['id'])->exists();
    }

    /** @return Collection<int, array{type: string, id: int, date: string}> */
    private function listEventKeysOfType(string $type): Collection
    {
        $dateColumn = self::DATE_COLUMN_BY_TYPE[$type];

        return $this->buildPendingQuery($type)->get(['id', $dateColumn])->map(fn (Model $record) => [
            'type' => $type,
            'id' => $record->id,
            'date' => $record->{$dateColumn}->toDateString(),
        ]);
    }

    /** @return Builder<Assessment>|Builder<Payment> */
    private function buildPendingQuery(string $type): Builder
    {
        return match ($type) {
            self::TYPE_ASSESSMENT => Assessment::query()->current()->where('assessments.gross_total', '>', 0)
                ->whereNotExists($this->buildOriginalQuery('assessments', 'assessment')),
            self::TYPE_PAYMENT => Payment::query()->valid()
                ->whereNotExists($this->buildOriginalQuery('payments', 'payment')),
            self::TYPE_PAYMENT_VOID => Payment::query()->voided()
                ->whereExists($this->buildOriginalQuery('payments', 'payment')->whereNull('journal_entries.reversed_by_id')),
            self::TYPE_ASSESSMENT_REVERSAL => Assessment::query()->where('assessments.status', Assessment::STATUS_SUPERSEDED)
                ->whereExists($this->buildOriginalQuery('assessments', 'assessment')->whereNull('journal_entries.reversed_by_id')),
            self::TYPE_CLOSEOUT_OVER_SHORT => CashierCloseout::query()->verified()->where('cashier_closeouts.over_short', '!=', 0)
                ->whereNotExists($this->buildOriginalQuery('cashier_closeouts', 'cashier_closeout')),
            self::TYPE_BANK_DEPOSIT => BankDeposit::query()->valid()
                ->whereNotExists($this->buildOriginalQuery('bank_deposits', 'bank_deposit')),
            self::TYPE_BANK_DEPOSIT_VOID => BankDeposit::query()->voided()
                ->whereExists($this->buildOriginalQuery('bank_deposits', 'bank_deposit')->whereNull('journal_entries.reversed_by_id')),
            self::TYPE_GOVERNMENT_COLLECTION => GovernmentCollection::query()->valid()
                ->whereNotExists($this->buildOriginalQuery('government_collections', 'government_collection')),
            self::TYPE_GOVERNMENT_COLLECTION_VOID => GovernmentCollection::query()->voided()
                ->whereExists($this->buildOriginalQuery('government_collections', 'government_collection')->whereNull('journal_entries.reversed_by_id')),
            // a disallowance can be made again after an undo, so only an unreversed original counts as posted
            self::TYPE_GOVERNMENT_DISALLOWANCE => GovernmentClaimLine::query()->where('government_claim_lines.status', GovernmentClaimLine::STATUS_DISALLOWED)
                ->whereNotExists($this->buildOriginalQuery('government_claim_lines', 'government_disallowance')->whereNull('journal_entries.reversed_by_id')),
            self::TYPE_GOVERNMENT_DISALLOWANCE_UNDO => GovernmentClaimLine::query()->where('government_claim_lines.status', '!=', GovernmentClaimLine::STATUS_DISALLOWED)
                ->whereExists($this->buildOriginalQuery('government_claim_lines', 'government_disallowance')->whereNull('journal_entries.reversed_by_id')),
            self::TYPE_DISBURSEMENT_VOUCHER => DisbursementVoucher::query()->where('disbursement_vouchers.status', DisbursementVoucher::STATUS_RELEASED)
                ->whereNotExists($this->buildOriginalQuery('disbursement_vouchers', 'disbursement_voucher')),
            self::TYPE_DISBURSEMENT_VOUCHER_VOID => DisbursementVoucher::query()->where('disbursement_vouchers.status', DisbursementVoucher::STATUS_VOIDED)
                ->whereExists($this->buildOriginalQuery('disbursement_vouchers', 'disbursement_voucher')->whereNull('journal_entries.reversed_by_id')),
            self::TYPE_PAYROLL_RUN => PayrollRun::query()->where('payroll_runs.status', PayrollRun::STATUS_APPROVED)
                ->whereNotExists($this->buildOriginalQuery('payroll_runs', 'payroll_run')),
            self::TYPE_PAYROLL_PAYMENT => PayrollPayment::query()
                ->whereNotExists($this->buildOriginalQuery('payroll_payments', 'payroll_payment')),
        };
    }

    private function buildOriginalQuery(string $table, string $sourceType): QueryBuilder
    {
        return DB::table('journal_entries')->selectRaw('1')
            ->whereColumn('journal_entries.source_id', $table.'.id')
            ->where('journal_entries.source_type', $sourceType)
            ->whereNull('journal_entries.reversal_of_id');
    }

    /**
     * @param  array{type: string, id: int, date: string}  $eventKey
     * @return array{string, int, int}
     */
    private function buildSortKey(array $eventKey): array
    {
        return [$eventKey['date'], array_search($eventKey['type'], self::TYPE_ORDER, true), $eventKey['id']];
    }

    /**
     * @param  array{type: string, id: int, date: string}  $eventKey
     * @return array{type: string, date: string, record: Model, reason: string}
     */
    private function buildEvent(array $eventKey, Model $record): array
    {
        return ['type' => $eventKey['type'], 'date' => $eventKey['date'], 'record' => $record, 'reason' => $this->resolvePendingReason($eventKey, $record)];
    }

    /** @param  array{type: string, id: int, date: string}  $eventKey */
    public function resolvePendingReason(array $eventKey, Model $record): string
    {
        return $this->isInClosedMonth($eventKey['date']) ? self::REASON_PERIOD_CLOSED : $this->resolveReason($eventKey['type'], $record);
    }

    private function resolveReason(string $type, Model $record): string
    {
        if (in_array($type, self::REVERSAL_TYPES, true)) {
            return self::REASON_NOT_POSTED;
        }

        $recordAccounts = PostingMapping::applyRecordAccounts($this->accountsByPurpose, $record);
        $neededAccounts = collect(BillingEntryBuilder::buildLines($record))->map(fn (array $line) => $recordAccounts->get($line['purpose']));

        return match (true) {
            $neededAccounts->contains(fn (?Account $account) => $account === null) => self::REASON_MAPPING_MISSING,
            $neededAccounts->contains(fn (Account $account) => ! $account->is_active) => self::REASON_ACCOUNT_INACTIVE,
            default => self::REASON_NOT_POSTED,
        };
    }
}
