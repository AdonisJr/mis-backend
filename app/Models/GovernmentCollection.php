<?php

namespace App\Models;

use Database\Factories\GovernmentCollectionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class GovernmentCollection extends Model
{
    /** @use HasFactory<GovernmentCollectionFactory> */
    use HasFactory;

    public const STATUS_VALID = 'valid';

    public const STATUS_VOIDED = 'voided';

    public const STATUSES = [self::STATUS_VALID, self::STATUS_VOIDED];

    public const ROW_RELATIONS = ['bankAccount', 'recorder', 'voider', 'lines'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['reference_no', 'remarks'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'collection_date' => 'date',
            'amount' => 'decimal:2',
            'voided_at' => 'datetime',
            'government_claim_id' => 'integer',
            'bank_account_id' => 'integer',
            'recorded_by' => 'integer',
            'voided_by' => 'integer',
        ];
    }

    /** @return BelongsTo<GovernmentClaim, $this> */
    public function claim(): BelongsTo
    {
        // the column is government_claim_id; Laravel would guess claim_id
        return $this->belongsTo(GovernmentClaim::class, 'government_claim_id');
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

    /** @return BelongsToMany<GovernmentClaimLine, $this> */
    public function lines(): BelongsToMany
    {
        return $this->belongsToMany(GovernmentClaimLine::class, 'government_collection_lines')
            ->using(GovernmentCollectionLine::class)
            ->withPivot('amount')
            ->withTimestamps();
    }

    /** @param Builder<GovernmentCollection> $query */
    public function scopeValid(Builder $query): void
    {
        $query->whereNull('government_collections.voided_at');
    }

    /** @param Builder<GovernmentCollection> $query */
    public function scopeVoided(Builder $query): void
    {
        $query->whereNotNull('government_collections.voided_at');
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }
}
