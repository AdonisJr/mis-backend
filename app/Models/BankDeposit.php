<?php

namespace App\Models;

use Database\Factories\BankDepositFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class BankDeposit extends Model
{
    /** @use HasFactory<BankDepositFactory> */
    use HasFactory;

    public const NUMBER_FORMAT = 'DS-%06d';

    public const STATUS_VALID = 'valid';

    public const STATUS_VOIDED = 'voided';

    public const STATUSES = [self::STATUS_VALID, self::STATUS_VOIDED];

    public const TRANSACTION_ATTEMPTS = 3;

    public const MAX_CLOSEOUTS = 20;

    public const ROW_RELATIONS = ['bankAccount', 'closeouts.cashier', 'recorder', 'voider'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['slip_reference', 'remarks'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'deposit_date' => 'date',
            'cash_amount' => 'decimal:2',
            'check_amount' => 'decimal:2',
            'amount' => 'decimal:2',
            'voided_at' => 'datetime',
            'bank_account_id' => 'integer',
            'recorded_by' => 'integer',
            'voided_by' => 'integer',
        ];
    }

    /** @return BelongsTo<Account, $this> */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'bank_account_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return BelongsTo<User, $this> */
    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /** @return BelongsToMany<CashierCloseout, $this> */
    public function closeouts(): BelongsToMany
    {
        return $this->belongsToMany(CashierCloseout::class, 'bank_deposit_closeouts')
            ->using(BankDepositCloseout::class)
            ->withPivot('cash_amount', 'check_amount', 'amount')
            ->withTimestamps();
    }

    /** @param Builder<BankDeposit> $query */
    public function scopeValid(Builder $query): void
    {
        $query->whereNull('bank_deposits.voided_at');
    }

    /** @param Builder<BankDeposit> $query */
    public function scopeVoided(Builder $query): void
    {
        $query->whereNotNull('bank_deposits.voided_at');
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }
}
