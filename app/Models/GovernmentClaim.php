<?php

namespace App\Models;

use App\Support\GovernmentClaimEligibility;
use App\Support\PaymentAllocation;
use Brick\Math\BigDecimal;
use Database\Factories\GovernmentClaimFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GovernmentClaim extends Model
{
    /** @use HasFactory<GovernmentClaimFactory> */
    use HasFactory;

    public const NUMBER_FORMAT = 'GC-%06d';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_SUBMITTED, self::STATUS_SETTLED, self::STATUS_CANCELLED];

    public const ACTIVE_STATUSES = [self::STATUS_DRAFT, self::STATUS_SUBMITTED, self::STATUS_SETTLED];

    public const CLAIMED_STATUSES = [self::STATUS_SUBMITTED, self::STATUS_SETTLED];

    public const TRANSACTION_ATTEMPTS = 3;

    // an SHS voucher batch can run to several hundred students
    public const MAX_LINES = 1000;

    public const ROW_RELATIONS = ['schoolYear', 'discountType', 'lines', 'collections'];

    public const DETAIL_RELATIONS = [
        'schoolYear', 'discountType', 'creator', 'submitter', 'canceller',
        'lines.student', 'lines.disallower',
        'collections.bankAccount', 'collections.recorder', 'collections.voider', 'collections.lines',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['claim_date', 'reference_no', 'remarks'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'claim_date' => 'date',
            'submitted_at' => 'datetime',
            'settled_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'school_year_id' => 'integer',
            'discount_type_id' => 'integer',
            'created_by' => 'integer',
            'submitted_by' => 'integer',
            'cancelled_by' => 'integer',
        ];
    }

    /** @return BelongsTo<SchoolYear, $this> */
    public function schoolYear(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class);
    }

    /** @return BelongsTo<DiscountType, $this> */
    public function discountType(): BelongsTo
    {
        return $this->belongsTo(DiscountType::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** @return HasMany<GovernmentClaimLine, $this> */
    public function lines(): HasMany
    {
        // chaperone: each line carries its claim, so the line resource reads the claim status without a query per line
        return $this->hasMany(GovernmentClaimLine::class)->chaperone('claim')->orderBy('id');
    }

    /** @return HasMany<GovernmentCollection, $this> */
    public function collections(): HasMany
    {
        return $this->hasMany(GovernmentCollection::class)->orderByDesc('id');
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isSubmitted(): bool
    {
        return $this->status === self::STATUS_SUBMITTED;
    }

    public function calculateClaimedTotal(): BigDecimal
    {
        return PaymentAllocation::sumAmounts($this->lines->pluck('claimed_amount'));
    }

    public function calculateOpenTotal(): BigDecimal
    {
        return $this->sumLinesWithStatus(GovernmentClaimLine::STATUS_OPEN);
    }

    public function calculateDisallowedTotal(): BigDecimal
    {
        return $this->sumLinesWithStatus(GovernmentClaimLine::STATUS_DISALLOWED);
    }

    public function calculateCollectedTotal(): BigDecimal
    {
        return PaymentAllocation::sumAmounts($this->collections->reject(fn (GovernmentCollection $collection) => $collection->isVoided())->pluck('amount'));
    }

    /** A submitted claim with no open line settles; a settled claim with an open line reopens. Call under the claim lock. */
    public function refreshSettledStatus(): void
    {
        $hasOpenLine = $this->lines()->where('status', GovernmentClaimLine::STATUS_OPEN)->exists();
        $this->unsetRelation('lines');

        if ($this->status === self::STATUS_SUBMITTED && ! $hasOpenLine) {
            $this->forceFill(['status' => self::STATUS_SETTLED, 'settled_at' => now()])->save();

            return;
        }

        if ($this->status === self::STATUS_SETTLED && $hasOpenLine) {
            $this->forceFill(['status' => self::STATUS_SUBMITTED, 'settled_at' => null])->save();
        }
    }

    public function loadDetail(): self
    {
        $this->unsetRelation('lines');
        $this->unsetRelation('collections');
        $this->load(self::DETAIL_RELATIONS);
        GovernmentClaimEligibility::assignCurrentAmounts($this);

        return $this;
    }

    public static function lockForWrite(int $id): self
    {
        return self::lockForUpdate()->findOrFail($id);
    }

    private function sumLinesWithStatus(string $status): BigDecimal
    {
        return PaymentAllocation::sumAmounts($this->lines->where('status', $status)->pluck('claimed_amount'));
    }
}
