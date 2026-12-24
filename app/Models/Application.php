<?php

namespace App\Models;

use Database\Factories\ApplicationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Application extends Model
{
    /** @use HasFactory<ApplicationFactory> */
    use HasFactory;

    public const STAGE_APPLIED = 'applied';

    public const STAGE_SCREENING = 'screening';

    public const STAGE_INTERVIEW = 'interview';

    public const STAGE_DEMO_TEACHING = 'demo_teaching';

    public const STAGE_OFFER = 'offer';

    public const STAGE_HIRED = 'hired';

    public const STAGE_REJECTED = 'rejected';

    public const STAGE_WITHDRAWN = 'withdrawn';

    public const STAGES = [
        self::STAGE_APPLIED, self::STAGE_SCREENING, self::STAGE_INTERVIEW, self::STAGE_DEMO_TEACHING,
        self::STAGE_OFFER, self::STAGE_HIRED, self::STAGE_REJECTED, self::STAGE_WITHDRAWN,
    ];

    public const PIPELINE_STAGES = [self::STAGE_APPLIED, self::STAGE_SCREENING, self::STAGE_INTERVIEW, self::STAGE_DEMO_TEACHING, self::STAGE_OFFER];

    public const TERMINAL_STAGES = [self::STAGE_HIRED, self::STAGE_REJECTED, self::STAGE_WITHDRAWN];

    public const PURGEABLE_STAGES = [self::STAGE_REJECTED, self::STAGE_WITHDRAWN];

    public const MOVE_STAGES = [
        self::STAGE_SCREENING, self::STAGE_INTERVIEW, self::STAGE_DEMO_TEACHING, self::STAGE_OFFER,
        self::STAGE_REJECTED, self::STAGE_WITHDRAWN,
    ];

    public const INVALID_TRANSITION_MESSAGE = 'The application cannot move from %s to %s.';

    public const CLOSED_MESSAGE = 'A hired, rejected or withdrawn application cannot change.';

    public const OPENING_NOT_OPEN_MESSAGE = 'Applications are accepted only for an open job opening.';

    public const DUPLICATE_MESSAGE = 'The applicant already applied to this job opening.';

    public const NOT_AT_OFFER_MESSAGE = 'Only an application at the offer stage can be hired.';

    public const APPLICANT_HIRED_MESSAGE = 'The applicant is already hired.';

    public const HIRE_RATE_REASON = 'Hired';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['applicant_id', 'job_opening_id'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'stage' => self::STAGE_APPLIED,
    ];

    /** @return BelongsTo<Applicant, $this> */
    public function applicant(): BelongsTo
    {
        return $this->belongsTo(Applicant::class);
    }

    /** @return BelongsTo<JobOpening, $this> */
    public function jobOpening(): BelongsTo
    {
        return $this->belongsTo(JobOpening::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function hiredEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'hired_employee_id');
    }

    /** @return HasMany<ApplicationStageEvent, $this> */
    public function stageEvents(): HasMany
    {
        return $this->hasMany(ApplicationStageEvent::class)->orderBy('id');
    }

    /** @return HasMany<Interview, $this> */
    public function interviews(): HasMany
    {
        return $this->hasMany(Interview::class);
    }

    public function isOpen(): bool
    {
        return ! in_array($this->stage, self::TERMINAL_STAGES, true);
    }

    // the job opening relation must be loaded
    public function canMoveTo(string $stage): bool
    {
        if (! $this->isOpen()) {
            return false;
        }

        if (in_array($stage, [self::STAGE_REJECTED, self::STAGE_WITHDRAWN], true)) {
            return true;
        }

        if ($stage === self::STAGE_DEMO_TEACHING && ! $this->jobOpening->requires_demo_teaching) {
            return false;
        }

        $targetIndex = array_search($stage, self::PIPELINE_STAGES, true);

        return $targetIndex !== false && $targetIndex > array_search($this->stage, self::PIPELINE_STAGES, true);
    }

    /** @return list<string> */
    public function listAllowedStages(): array
    {
        return array_values(array_filter(self::MOVE_STAGES, fn (string $stage) => $this->canMoveTo($stage)));
    }

    // the history row and the stage change are saved together; call inside a transaction
    public function changeStage(ApplicationStageEvent $pendingEvent): void
    {
        $pendingEvent->from_stage = $this->stage;
        $this->forceFill(['stage' => $pendingEvent->to_stage])->save();
        $this->stageEvents()->save($pendingEvent);
    }
}
