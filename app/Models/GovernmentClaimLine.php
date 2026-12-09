<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Database\Factories\GovernmentClaimLineFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use LogicException;

class GovernmentClaimLine extends Model
{
    /** @use HasFactory<GovernmentClaimLineFactory> */
    use HasFactory;

    public const STATUS_OPEN = 'open';

    public const STATUS_PAID = 'paid';

    public const STATUS_DISALLOWED = 'disallowed';

    public const STATUSES = [self::STATUS_OPEN, self::STATUS_PAID, self::STATUS_DISALLOWED];

    private const MISSING_CURRENT_MESSAGE = 'Assign the current amount before reading it.';

    private ?string $currentAmount = null;

    private ?int $currentAssessmentId = null;

    private bool $hasCurrentAmount = false;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['student_id', 'assessment_id', 'claimed_amount', 'reference_no'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'government_claim_id' => 'integer',
            'student_id' => 'integer',
            'assessment_id' => 'integer',
            'claimed_amount' => 'decimal:2',
            'disallowed_at' => 'datetime',
            'disallow_undone_at' => 'datetime',
            'disallowed_by' => 'integer',
            'disallow_undone_by' => 'integer',
        ];
    }

    /** @return BelongsTo<GovernmentClaim, $this> */
    public function claim(): BelongsTo
    {
        return $this->belongsTo(GovernmentClaim::class, 'government_claim_id');
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<Assessment, $this> */
    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function disallower(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disallowed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function undoer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disallow_undone_by');
    }

    /** @return BelongsToMany<GovernmentCollection, $this> */
    public function collections(): BelongsToMany
    {
        return $this->belongsToMany(GovernmentCollection::class, 'government_collection_lines')
            ->using(GovernmentCollectionLine::class)
            ->withPivot('amount')
            ->withTimestamps();
    }

    public function assignCurrentAmount(?int $assessmentId, string $amount): void
    {
        $this->currentAssessmentId = $assessmentId;
        $this->currentAmount = $amount;
        $this->hasCurrentAmount = true;
    }

    public function getCurrentAmount(): string
    {
        $this->guardCurrentAssigned();

        return $this->currentAmount;
    }

    public function getCurrentAssessmentId(): ?int
    {
        $this->guardCurrentAssigned();

        return $this->currentAssessmentId;
    }

    public function isChangedAfterClaim(): bool
    {
        $isNewAssessment = $this->getCurrentAssessmentId() !== $this->assessment_id;

        return $isNewAssessment && ! BigDecimal::of($this->getCurrentAmount())->isEqualTo($this->claimed_amount);
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public function isDisallowed(): bool
    {
        return $this->status === self::STATUS_DISALLOWED;
    }

    private function guardCurrentAssigned(): void
    {
        if (! $this->hasCurrentAmount) {
            throw new LogicException(self::MISSING_CURRENT_MESSAGE);
        }
    }
}
