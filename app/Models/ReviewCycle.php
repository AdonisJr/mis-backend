<?php

namespace App\Models;

use Database\Factories\ReviewCycleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReviewCycle extends Model
{
    /** @use HasFactory<ReviewCycleFactory> */
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_OPEN, self::STATUS_CLOSED];

    public const NOT_DRAFT_MESSAGE = 'Only a draft review cycle can change.';

    public const NOT_OPEN_MESSAGE = 'Only an open review cycle can be closed.';

    public const UNMAPPED_MESSAGE = 'Map a template for every active employee before opening the cycle. %d employee(s) have no position or no mapped template: %s.';

    public const INACTIVE_TEMPLATE_MESSAGE = 'Reactivate or replace the inactive template "%s" before opening the cycle.';

    public const DUPLICATE_ASSIGNMENT_MESSAGE = 'Each position and employment type can be mapped once.';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['name', 'school_year_id', 'period', 'start_date', 'due_date'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_DRAFT,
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
            'due_date' => 'date:Y-m-d',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<SchoolYear, $this> */
    public function schoolYear(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class);
    }

    /** @return HasMany<ReviewCycleTemplate, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(ReviewCycleTemplate::class)->orderBy('id');
    }

    /** @return HasMany<PerformanceReview, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(PerformanceReview::class);
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }
}
