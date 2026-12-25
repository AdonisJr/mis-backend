<?php

namespace App\Models;

use Database\Factories\PerformanceReviewFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PerformanceReview extends Model
{
    /** @use HasFactory<PerformanceReviewFactory> */
    use HasFactory;

    public const STATUS_NOT_STARTED = 'not_started';

    public const STATUS_IN_REVIEW = 'in_review';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_ACKNOWLEDGED = 'acknowledged';

    public const STATUSES = [self::STATUS_NOT_STARTED, self::STATUS_IN_REVIEW, self::STATUS_SUBMITTED, self::STATUS_ACKNOWLEDGED];

    public const EDITABLE_STATUSES = [self::STATUS_NOT_STARTED, self::STATUS_IN_REVIEW];

    public const REVIEWEE_VISIBLE_STATUSES = [self::STATUS_SUBMITTED, self::STATUS_ACKNOWLEDGED];

    public const METHOD_EMPLOYEE = 'employee';

    public const METHOD_PAPER = 'paper';

    public const ACTION_SCORE = 'score';

    public const ACTION_GOALS = 'goals';

    public const ACTION_OBSERVE = 'observe';

    public const ACTION_REASSIGN = 'reassign';

    public const ACTION_SUBMIT = 'submit';

    public const ACTION_REOPEN = 'reopen';

    public const ACTION_ACKNOWLEDGE = 'acknowledge';

    public const EVENT_START = 'start';

    public const EVENT_SUBMIT = 'submit';

    public const EVENT_REOPEN = 'reopen';

    public const EVENT_ACKNOWLEDGE = 'acknowledge';

    public const EVENT_REASSIGN = 'reassign';

    public const LOCKED_MESSAGE = 'A submitted or acknowledged review cannot change.';

    public const CYCLE_CLOSED_MESSAGE = 'The review cycle is not open.';

    public const NOT_IN_REVIEW_MESSAGE = 'Only a review in progress can be submitted.';

    public const INCOMPLETE_MESSAGE = 'Score every criterion before submitting the review.';

    public const NOT_SUBMITTED_MESSAGE = 'Only a submitted review can be acknowledged or reopened.';

    public const OWN_REVIEW_MESSAGE = 'You cannot score or change your own performance review.';

    public const SELF_REVIEWER_MESSAGE = 'An employee cannot review themselves.';

    public const INACTIVE_REVIEWER_MESSAGE = 'The reviewer must be an active employee.';

    public const NO_OBSERVATIONS_MESSAGE = 'This review template does not take classroom observations.';

    public const UNKNOWN_CRITERION_MESSAGE = 'The criterion is not part of this review template.';

    public const LIST_RELATIONS = ['cycle', 'employee.department', 'reviewer', 'template'];

    public const DETAIL_RELATIONS = [
        'cycle', 'employee.department', 'reviewer', 'template',
        'template.sections.criteria', 'scores', 'goals', 'observations.recordedBy', 'events.user', 'events.reviewer',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['review_cycle_id', 'employee_id', 'review_template_id', 'reviewer_employee_id'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_NOT_STARTED,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'overall_score' => 'decimal:2',
            'submitted_at' => 'datetime',
            'acknowledged_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ReviewCycle, $this> */
    public function cycle(): BelongsTo
    {
        return $this->belongsTo(ReviewCycle::class, 'review_cycle_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'reviewer_employee_id');
    }

    /** @return BelongsTo<ReviewTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(ReviewTemplate::class, 'review_template_id');
    }

    /** @return HasMany<PerformanceReviewScore, $this> */
    public function scores(): HasMany
    {
        return $this->hasMany(PerformanceReviewScore::class);
    }

    /** @return HasMany<PerformanceReviewGoal, $this> */
    public function goals(): HasMany
    {
        return $this->hasMany(PerformanceReviewGoal::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<ClassroomObservation, $this> */
    public function observations(): HasMany
    {
        return $this->hasMany(ClassroomObservation::class)->orderBy('observed_on')->orderBy('id');
    }

    /** @return HasMany<PerformanceReviewEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(PerformanceReviewEvent::class)->orderBy('id');
    }

    // the reviewer is the assigned one or the head of the reviewee's department, and never the reviewee; a separated reviewer sees nothing
    /** @param Builder<PerformanceReview> $query */
    public function scopeReviewableBy(Builder $query, Employee $reviewer): void
    {
        if ($reviewer->isSeparated()) {
            $query->whereKey([]);

            return;
        }

        $query->where('performance_reviews.employee_id', '!=', $reviewer->id)
            ->where(fn (Builder $scopeQuery) => $scopeQuery
                ->where('performance_reviews.reviewer_employee_id', $reviewer->id)
                ->orWhereHas('employee.department', fn (Builder $departmentQuery) => $departmentQuery->where('head_employee_id', $reviewer->id)));
    }

    /** @param Builder<PerformanceReview> $query */
    public function scopeVisibleToReviewee(Builder $query, Employee $reviewee): void
    {
        $query->where('performance_reviews.employee_id', $reviewee->id)
            ->whereIn('performance_reviews.status', self::REVIEWEE_VISIBLE_STATUSES);
    }

    public function isEditable(): bool
    {
        return in_array($this->status, self::EDITABLE_STATUSES, true);
    }

    // the employee relation must be loaded
    public function isAboutUser(User $user): bool
    {
        return $this->employee->user_id !== null && $this->employee->user_id === $user->id;
    }

    // the cycle and template relations must be loaded
    /** @return list<string> */
    public function listAllowedActions(): array
    {
        if ($this->status === self::STATUS_SUBMITTED) {
            return $this->cycle->isOpen() ? [self::ACTION_REOPEN, self::ACTION_ACKNOWLEDGE] : [self::ACTION_ACKNOWLEDGE];
        }

        if (! $this->isEditable() || ! $this->cycle->isOpen()) {
            return [];
        }

        $allowedActions = [self::ACTION_SCORE, self::ACTION_GOALS];

        if ($this->template->has_observations) {
            $allowedActions[] = self::ACTION_OBSERVE;
        }

        $allowedActions[] = self::ACTION_REASSIGN;

        if ($this->status === self::STATUS_IN_REVIEW && $this->overall_score !== null) {
            $allowedActions[] = self::ACTION_SUBMIT;
        }

        return $allowedActions;
    }

    public function recordEvent(PerformanceReviewEvent $pendingEvent): void
    {
        $this->events()->save($pendingEvent);
    }
}
