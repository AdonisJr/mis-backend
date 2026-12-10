<?php

namespace App\Models;

use Database\Factories\PayeeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payee extends Model
{
    /** @use HasFactory<PayeeFactory> */
    use HasFactory;

    public const TRANSACTION_ATTEMPTS = 3;

    public const USED_FLAG_ATTRIBUTE = 'vouchers_exists';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['name', 'tin', 'address', 'contact_no', 'email', 'default_expense_account_id'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['is_active' => true];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'default_expense_account_id' => 'integer',
        ];
    }

    /** @return BelongsTo<Account, $this> */
    public function defaultExpenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'default_expense_account_id');
    }

    /** @return HasMany<DisbursementVoucher, $this> */
    public function vouchers(): HasMany
    {
        return $this->hasMany(DisbursementVoucher::class);
    }

    /** @param Builder<Payee> $query */
    public function scopeWithSameName(Builder $query, string $name): void
    {
        $query->whereRaw('LOWER(name) = LOWER(?)', [$name]);
    }

    public function isUsed(): bool
    {
        // listPayees preloads the flag with withExists, so a list needs no query per row
        if (array_key_exists(self::USED_FLAG_ATTRIBUTE, $this->attributes)) {
            return (bool) $this->attributes[self::USED_FLAG_ATTRIBUTE];
        }

        return $this->vouchers()->exists();
    }
}
