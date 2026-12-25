<?php

namespace App\Models;

use Database\Factories\JobOpeningFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JobOpening extends Model
{
    /** @use HasFactory<JobOpeningFactory> */
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_OPEN = 'open';

    public const STATUS_ON_HOLD = 'on_hold';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_OPEN, self::STATUS_ON_HOLD, self::STATUS_CLOSED];

    public const TARGET_STATUSES = [self::STATUS_OPEN, self::STATUS_ON_HOLD, self::STATUS_CLOSED];

    public const SAME_STATUS_MESSAGE = 'The job opening already has this status.';

    public const HAS_APPLICATIONS_MESSAGE = 'The job opening has applications and cannot be deleted.';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'position_id',
        'department_id',
        'slots',
        'employment_type',
        'description',
        'qualifications',
        'requires_demo_teaching',
    ];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_DRAFT,
        'requires_demo_teaching' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'slots' => 'integer',
            'requires_demo_teaching' => 'boolean',
            'opened_on' => 'date:Y-m-d',
            'closed_on' => 'date:Y-m-d',
        ];
    }

    /** @return BelongsTo<Position, $this> */
    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return HasMany<Application, $this> */
    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    // opening stamps the first open date and clears the close date; closing stamps the close date
    public function applyStatus(string $status): void
    {
        $this->forceFill(['status' => $status]);

        if ($status === self::STATUS_OPEN) {
            $this->forceFill(['opened_on' => $this->opened_on ?? today(), 'closed_on' => null]);
        }

        if ($status === self::STATUS_CLOSED) {
            $this->forceFill(['closed_on' => today()]);
        }

        $this->save();
    }
}
