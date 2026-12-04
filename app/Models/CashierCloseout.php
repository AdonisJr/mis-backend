<?php

namespace App\Models;

use App\Support\CloseoutTotalsCalculator;
use Brick\Math\BigDecimal;
use Database\Factories\CashierCloseoutFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class CashierCloseout extends Model
{
    /** @use HasFactory<CashierCloseoutFactory> */
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_VERIFIED = 'verified';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_SUBMITTED, self::STATUS_VERIFIED];

    public const CLOSED_STATUSES = [self::STATUS_SUBMITTED, self::STATUS_VERIFIED];

    public const TRANSACTION_ATTEMPTS = 3;

    public const ROW_RELATIONS = ['cashier'];

    public const DETAIL_RELATIONS = ['cashier', 'denominations', 'submitter', 'verifier', 'reopener', 'deposits'];

    private const MONEY_SCALE = 2;

    /** @var Collection<int, Payment>|null */
    private ?Collection $dayPayments = null;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['remark'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cashier_id' => 'integer',
            'submitted_by' => 'integer',
            'verified_by' => 'integer',
            'reopened_by' => 'integer',
            'business_date' => 'date:Y-m-d',
            'expected_snapshot' => 'array',
            'counted_cash_total' => 'decimal:2',
            'counted_check_total' => 'decimal:2',
            'over_short' => 'decimal:2',
            'deposited_cash_total' => 'decimal:2',
            'deposited_check_total' => 'decimal:2',
            'deposited_total' => 'decimal:2',
            'is_changed_after_close' => 'boolean',
            'is_fully_deposited' => 'boolean',
            'submitted_at' => 'datetime',
            'verified_at' => 'datetime',
            'reopened_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    /** @return BelongsTo<User, $this> */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /** @return BelongsTo<User, $this> */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /** @return BelongsTo<User, $this> */
    public function reopener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }

    /** @return HasMany<CashierCloseoutDenomination, $this> */
    public function denominations(): HasMany
    {
        return $this->hasMany(CashierCloseoutDenomination::class);
    }

    /** @return BelongsToMany<BankDeposit, $this> */
    public function deposits(): BelongsToMany
    {
        return $this->belongsToMany(BankDeposit::class, 'bank_deposit_closeouts')
            ->using(BankDepositCloseout::class)
            ->withPivot(['cash_amount', 'check_amount', 'amount'])
            ->withTimestamps();
    }

    /** @param Builder<CashierCloseout> $query */
    public function scopeVerified(Builder $query): void
    {
        $query->where('cashier_closeouts.status', self::STATUS_VERIFIED);
    }

    /**
     * Locks the cashier's user row first, then the day's closeout row if one exists: the user row serialises
     * the day even before a closeout row is created.
     */
    public static function lockForDay(int $cashierId, string $businessDate): ?self
    {
        User::whereKey($cashierId)->lockForUpdate()->first();

        // plain equality on the unique index: whereDate would defeat it and lock every closeout of the cashier
        return self::where('cashier_id', $cashierId)->where('business_date', $businessDate)->lockForUpdate()->first();
    }

    public static function buildUnsavedDraft(User $cashier, string $businessDate): self
    {
        $draft = new self;
        $draft->forceFill([
            'cashier_id' => $cashier->id,
            'business_date' => $businessDate,
            'status' => self::STATUS_DRAFT,
            'counted_cash_total' => '0.00',
            'counted_check_total' => '0.00',
            'deposited_cash_total' => '0.00',
            'deposited_check_total' => '0.00',
            'deposited_total' => '0.00',
            'is_changed_after_close' => false,
            'is_fully_deposited' => false,
        ]);
        $draft->setRelation('cashier', $cashier);
        $draft->setRelation('denominations', new Collection);
        $draft->setRelation('deposits', new Collection);

        return $draft;
    }

    public function isClosed(): bool
    {
        return in_array($this->status, self::CLOSED_STATUSES, true);
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isSubmitted(): bool
    {
        return $this->status === self::STATUS_SUBMITTED;
    }

    public function flagChangedAfterClose(): void
    {
        $this->forceFill(['is_changed_after_close' => true])->save();
    }

    public function canBeReviewedBy(User $user): bool
    {
        return $user->roles->whereIn('name', Role::CASH_CONTROL_ROLES)->isNotEmpty();
    }

    /** @param  Collection<int, Payment>  $dayPayments */
    public function assignDayPayments(Collection $dayPayments): static
    {
        $this->dayPayments = $dayPayments;

        return $this;
    }

    /** @return Collection<int, Payment> */
    public function getDayPayments(): Collection
    {
        return $this->dayPayments ??= CloseoutTotalsCalculator::listDayPayments($this);
    }

    public function calculateCountedTotal(): BigDecimal
    {
        return BigDecimal::of($this->counted_cash_total)->plus($this->counted_check_total)->toScale(self::MONEY_SCALE);
    }

    public function calculateRemainingAmount(): BigDecimal
    {
        return $this->calculateCountedTotal()->minus($this->deposited_total)->toScale(self::MONEY_SCALE);
    }

    public function calculateRemainingCashAmount(): BigDecimal
    {
        return BigDecimal::max(BigDecimal::of($this->counted_cash_total)->minus($this->deposited_cash_total), BigDecimal::zero())->toScale(self::MONEY_SCALE);
    }

    public function calculateRemainingCheckAmount(): BigDecimal
    {
        return BigDecimal::max(BigDecimal::of($this->counted_check_total)->minus($this->deposited_check_total), BigDecimal::zero())->toScale(self::MONEY_SCALE);
    }

    public function adjustDepositedTotals(BigDecimal $cashDelta, BigDecimal $checkDelta): void
    {
        $depositedCash = BigDecimal::of($this->deposited_cash_total)->plus($cashDelta)->toScale(self::MONEY_SCALE);
        $depositedCheck = BigDecimal::of($this->deposited_check_total)->plus($checkDelta)->toScale(self::MONEY_SCALE);
        $this->forceFill([
            'deposited_cash_total' => (string) $depositedCash,
            'deposited_check_total' => (string) $depositedCheck,
            'deposited_total' => (string) $depositedCash->plus($depositedCheck),
        ]);
        $this->forceFill(['is_fully_deposited' => $this->calculateRemainingAmount()->isZero()])->save();
    }
}
