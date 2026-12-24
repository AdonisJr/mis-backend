<?php

namespace App\Models;

use Database\Factories\EmployeeChangeRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmployeeChangeRequest extends Model
{
    /** @use HasFactory<EmployeeChangeRequestFactory> */
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_REJECTED, self::STATUS_CANCELLED];

    public const CHANGEABLE_FIELDS = [
        'address',
        'contact',
        'personal_email',
        'emergency_contact_name',
        'emergency_contact_relationship',
        'emergency_contact_number',
    ];

    public const TRANSACTION_ATTEMPTS = 3;

    public const UNCHANGED_MESSAGE = 'The requested values match your current record.';

    public const PENDING_EXISTS_MESSAGE = 'You already have a pending change request. Cancel it or wait for HR to decide.';

    public const NOT_CANCELLABLE_MESSAGE = 'Only a pending change request can be cancelled.';

    public const NOT_PENDING_MESSAGE = 'Only a pending request can be approved or rejected.';

    public const SELF_DECISION_MESSAGE = 'You cannot approve or reject your own change request.';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['requested_values', 'reason'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_PENDING,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'requested_values' => 'array',
            'decided_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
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

    /** @return HasMany<EmployeeChangeRequestEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(EmployeeChangeRequestEvent::class)->orderBy('id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /** @return list<string> */
    public function listRequestedFields(): array
    {
        return array_keys($this->requested_values);
    }
}
