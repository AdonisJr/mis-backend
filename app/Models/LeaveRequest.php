<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\LeaveRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeaveRequest extends Model
{
    /** @use HasFactory<LeaveRequestFactory> */
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_REJECTED, self::STATUS_CANCELLED];

    public const ACTIVE_STATUSES = [self::STATUS_PENDING, self::STATUS_APPROVED];

    public const PORTION_AM = 'am';

    public const PORTION_PM = 'pm';

    public const PORTIONS = [self::PORTION_AM, self::PORTION_PM];

    public const TRANSACTION_ATTEMPTS = 3;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['start_date', 'end_date', 'half_day_portion', 'reason', 'is_confirmed'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'is_confirmed' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'days' => 'decimal:2',
            'days_by_year' => 'array',
            'is_paid' => 'boolean',
            'is_confirmed' => 'boolean',
            'decided_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }

    /** @return HasMany<LeaveRequestEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(LeaveRequestEvent::class)->orderBy('id');
    }

    /** @return HasMany<LeaveBalanceEntry, $this> */
    public function balanceEntries(): HasMany
    {
        return $this->hasMany(LeaveBalanceEntry::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    // pending, or approved with a start date strictly after today
    public function isCancellableOn(CarbonInterface $today): bool
    {
        if ($this->isPending()) {
            return true;
        }

        return $this->isApproved() && $this->start_date->toDateString() > $today->toDateString();
    }

    public function coversDate(string $dateKey): bool
    {
        return $this->start_date->toDateString() <= $dateKey && $this->end_date->toDateString() >= $dateKey;
    }
}
