<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\PayrollRunFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class PayrollRun extends Model
{
    /** @use HasFactory<PayrollRunFactory> */
    use HasFactory;

    public const TYPE_REGULAR = 'regular';

    public const TYPE_OFF_CYCLE = 'off_cycle';

    public const TYPES = [self::TYPE_REGULAR, self::TYPE_OFF_CYCLE];

    public const PURPOSE_THIRTEENTH_MONTH = 'thirteenth_month';

    public const PURPOSE_ANNUALIZATION = 'annualization';

    public const PURPOSE_FINAL_PAY = 'final_pay';

    public const PURPOSES = [self::PURPOSE_THIRTEENTH_MONTH, self::PURPOSE_ANNUALIZATION, self::PURPOSE_FINAL_PAY];

    public const ANNUALIZING_PURPOSES = [self::PURPOSE_ANNUALIZATION, self::PURPOSE_FINAL_PAY];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_COMPUTED = 'computed';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_POSTED = 'posted';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_COMPUTED, self::STATUS_APPROVED, self::STATUS_POSTED, self::STATUS_PAID, self::STATUS_CANCELLED];

    public const LIVE_STATUSES = [self::STATUS_DRAFT, self::STATUS_COMPUTED, self::STATUS_APPROVED, self::STATUS_POSTED, self::STATUS_PAID];

    public const POSTED_STATUSES = [self::STATUS_POSTED, self::STATUS_PAID];

    public const EDITABLE_STATUSES = [self::STATUS_DRAFT, self::STATUS_COMPUTED];

    public const LOCKING_STATUSES = [self::STATUS_APPROVED, self::STATUS_POSTED, self::STATUS_PAID];

    // posting lowers the loan balance, so only an approved run still reserves its loan items
    public const UNPAID_STATUSES = [self::STATUS_APPROVED];

    public const NUMBER_FORMAT = 'PR-%06d';

    public const TRANSACTION_ATTEMPTS = 3;

    public const TOTAL_ATTRIBUTES = ['gross_pay', 'employee_shares', 'withholding_tax', 'deductions', 'deferred', 'net_pay', 'employer_shares'];

    public const BLOCKED_COUNT_ATTRIBUTE = 'blocked_lines_count';

    public const BANK_LINE_COUNT_ATTRIBUTE = 'bank_lines_count';

    public const GENERATED_PAYSLIP_COUNT_ATTRIBUTE = 'generated_payslips_count';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['type', 'purpose', 'thirteenth_month_percent', 'pay_period_id', 'pay_date', 'month_start'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_DRAFT,
        'employee_count' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pay_date' => 'date:Y-m-d',
            'month_start' => 'date:Y-m-d',
            'data_through' => 'date:Y-m-d',
            'thirteenth_month_percent' => 'integer',
            'employee_count' => 'integer',
            'gross_pay' => 'decimal:2',
            'employee_shares' => 'decimal:2',
            'withholding_tax' => 'decimal:2',
            'deductions' => 'decimal:2',
            'deferred' => 'decimal:2',
            'net_pay' => 'decimal:2',
            'employer_shares' => 'decimal:2',
            'computed_at' => 'datetime',
            'approved_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'posted_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PayPeriod, $this> */
    public function payPeriod(): BelongsTo
    {
        return $this->belongsTo(PayPeriod::class);
    }

    /** @return HasMany<PayrollRunLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PayrollRunLine::class, 'payroll_run_id');
    }

    /** @return HasManyThrough<PayrollPayslip, PayrollRunLine, $this> */
    public function payslips(): HasManyThrough
    {
        return $this->hasManyThrough(PayrollPayslip::class, PayrollRunLine::class, 'payroll_run_id', 'payroll_run_line_id');
    }

    /** @return HasMany<PayrollRunMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(PayrollRunMember::class, 'payroll_run_id');
    }

    /** @return HasMany<PayrollRunAdjustment, $this> */
    public function adjustments(): HasMany
    {
        return $this->hasMany(PayrollRunAdjustment::class, 'payroll_run_id');
    }

    /** @return HasMany<PayrollPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(PayrollPayment::class, 'payroll_run_id')->orderBy('id');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function preparers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'payroll_run_preparers', 'payroll_run_id', 'user_id')->withTimestamps();
    }

    /** @return BelongsTo<User, $this> */
    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    /** @return BelongsTo<User, $this> */
    public function computer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'computed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    // the relations and the line counts PayrollRunResource reads, loaded once whatever the caller already loaded
    public function loadHeader(): self
    {
        return $this->loadMissing(['payPeriod.paySchedule', 'preparer', 'computer', 'approver', 'canceller', 'preparers'])
            ->loadCount(self::listHeaderCounts());
    }

    /** @return array<string, \Closure(Builder<PayrollRunLine>): void> */
    public static function listHeaderCounts(): array
    {
        return [
            'lines as '.self::BLOCKED_COUNT_ATTRIBUTE => fn (Builder $query) => $query->where('is_blocked', true),
            'lines as '.self::BANK_LINE_COUNT_ATTRIBUTE => fn (Builder $query) => $query->where('payment_method', Employee::PAYMENT_METHOD_BANK)->where('net_pay', '>', 0),
            'lines as '.self::GENERATED_PAYSLIP_COUNT_ATTRIBUTE => fn (Builder $query) => $query->whereHas('payslip', fn (Builder $payslipQuery) => $payslipQuery->whereNotNull('generated_at')),
        ];
    }

    // the posted runs of one month: the rule of Remittance due and of every government report
    /** @param Builder<PayrollRun> $query */
    public function scopePostedInMonth(Builder $query, string $monthStart): void
    {
        $query->whereIn('payroll_runs.status', self::POSTED_STATUSES)->whereDate('payroll_runs.month_start', $monthStart);
    }

    /** @param Builder<PayrollRun> $query */
    public function scopeLocking(Builder $query): void
    {
        $query->whereIn('payroll_runs.status', self::LOCKING_STATUSES);
    }

    /** @param Builder<PayrollRun> $query */
    public function scopeLiveRegularFor(Builder $query, int $payPeriodId): void
    {
        $query->where('payroll_runs.type', self::TYPE_REGULAR)
            ->where('payroll_runs.pay_period_id', $payPeriodId)
            ->whereIn('payroll_runs.status', self::LIVE_STATUSES);
    }

    /** @param Builder<PayrollRun> $query */
    public function scopeEditable(Builder $query): void
    {
        $query->whereIn('payroll_runs.status', self::EDITABLE_STATUSES);
    }

    /**
     * @param  Builder<PayrollRun>  $runQuery
     * @param  list<int>  $employeeIds
     * @return list<int> the employees that have a line or an included member row in the runs of the query
     */
    public static function listEmployeeIdsInRuns(Builder $runQuery, array $employeeIds): array
    {
        $runIds = $runQuery->pluck('payroll_runs.id');
        $memberIds = PayrollRunMember::whereIn('payroll_run_id', $runIds)->whereIn('employee_id', $employeeIds)->where('is_excluded', false)->pluck('employee_id');
        $lineIds = PayrollRunLine::whereIn('payroll_run_id', $runIds)->whereIn('employee_id', $employeeIds)->pluck('employee_id');

        return $memberIds->merge($lineIds)->map(fn ($employeeId) => (int) $employeeId)->unique()->values()->all();
    }

    /** @param Builder<PayrollRun> $query */
    public function scopeLiveFinalPayFor(Builder $query, int $employeeId): void
    {
        $query->where('payroll_runs.purpose', self::PURPOSE_FINAL_PAY)
            ->where('payroll_runs.status', '!=', self::STATUS_CANCELLED)
            ->whereHas('members', fn (Builder $memberQuery) => $memberQuery->where('employee_id', $employeeId));
    }

    // the caller opens the transaction; this must be its first statement on the run
    public static function lockForWrite(int $id): self
    {
        return self::query()->lockForUpdate()->findOrFail($id);
    }

    // regular runs of a schedule are approved in period order (MIS-54 D5): an earlier period with a run still being edited blocks approval
    public static function hasEditableRunBefore(PayPeriod $period): bool
    {
        return self::query()
            ->where('type', self::TYPE_REGULAR)
            ->whereIn('status', self::EDITABLE_STATUSES)
            ->whereIn('pay_period_id', self::selectSchedulePeriodIds($period)->whereDate('start_date', '<', $period->start_date->toDateString()))
            ->exists();
    }

    public static function hasLockedRunAfter(PayPeriod $period): bool
    {
        return self::query()
            ->locking()
            ->where('type', self::TYPE_REGULAR)
            ->whereIn('pay_period_id', self::selectSchedulePeriodIds($period)->whereDate('start_date', '>', $period->start_date->toDateString()))
            ->exists();
    }

    /** @return Builder<PayPeriod> */
    private static function selectSchedulePeriodIds(PayPeriod $period): Builder
    {
        return PayPeriod::query()->where('pay_schedule_id', $period->pay_schedule_id)->select('id');
    }

    public function isRegular(): bool
    {
        return $this->type === self::TYPE_REGULAR;
    }

    public function isAnnualizing(): bool
    {
        return in_array($this->purpose, self::ANNUALIZING_PURPOSES, true);
    }

    public function isFinalPay(): bool
    {
        return $this->purpose === self::PURPOSE_FINAL_PAY;
    }

    // a regular run and a final pay run settle the deferral, carried-day and loan ledgers
    public function isSettlingLedgers(): bool
    {
        return $this->isRegular() || $this->isFinalPay();
    }

    // a final pay run belongs to the separation year (its data date); every other run to the year of its pay date
    public function findPurposeYear(): int
    {
        if ($this->isFinalPay() && $this->data_through !== null) {
            return $this->data_through->year;
        }

        return $this->pay_date->year;
    }

    /** @param list<int> $employeeIds */
    public function addMembers(array $employeeIds): void
    {
        foreach ($employeeIds as $employeeId) {
            $this->members()->create(['employee_id' => $employeeId]);
        }
    }

    public function isEditable(): bool
    {
        return in_array($this->status, self::EDITABLE_STATUSES, true);
    }

    public function isComputed(): bool
    {
        return $this->status === self::STATUS_COMPUTED;
    }

    public function isPosted(): bool
    {
        return $this->status === self::STATUS_POSTED;
    }

    // the header count must be loaded (loadHeader or listHeaderCounts)
    public function hasPayslipFiles(): bool
    {
        return in_array($this->status, self::LOCKING_STATUSES, true) && $this->countGeneratedPayslips() > 0;
    }

    public function canGeneratePayslips(): bool
    {
        return in_array($this->status, self::LOCKING_STATUSES, true) && $this->countGeneratedPayslips() < $this->employee_count;
    }

    public function canEmailPayslips(): bool
    {
        return in_array($this->status, self::POSTED_STATUSES, true) && $this->countGeneratedPayslips() > 0;
    }

    public function countGeneratedPayslips(): int
    {
        return (int) $this->getAttribute(self::GENERATED_PAYSLIP_COUNT_ATTRIBUTE);
    }

    public function hasUnpaidLines(): bool
    {
        return $this->lines()->unpaidPayable()->exists();
    }

    // the caller holds the run lock; the pay period is locked here when the caller has not done it already
    public function markPaid(): void
    {
        if ($this->isRegular()) {
            PayPeriod::lockForUpdate()->findOrFail($this->pay_period_id)->forceFill(['status' => PayPeriod::STATUS_PAID])->save();
        }

        $this->forceFill(['status' => self::STATUS_PAID, 'paid_at' => now()])->save();
    }

    public function isPreparedBy(User $user): bool
    {
        if ($this->relationLoaded('preparers')) {
            return $this->preparers->contains('id', $user->id);
        }

        return $this->preparers()->whereKey($user->id)->exists();
    }

    public function addPreparer(User $user): void
    {
        $this->preparers()->syncWithoutDetaching([$user->id]);
    }

    // the cut-off date of every line; a run of an off-cycle type, or one computed before its period had a finished day, has none
    public function findAsOf(): ?CarbonImmutable
    {
        if (! $this->isRegular() || $this->data_through === null) {
            return null;
        }

        $period = $this->payPeriod;
        $dataThrough = $this->data_through->toImmutable();

        if ($dataThrough->lessThan($period->start_date)) {
            return null;
        }

        return $dataThrough->min($period->end_date->toImmutable());
    }
}
