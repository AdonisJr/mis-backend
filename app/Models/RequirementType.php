<?php

namespace App\Models;

use Database\Factories\RequirementTypeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RequirementType extends Model
{
    /** @use HasFactory<RequirementTypeFactory> */
    use HasFactory;

    public const APPLIES_TO_ALL = 'all';

    public const APPLIES_TO_NEW = Student::ADMISSION_TYPE_NEW;

    public const APPLIES_TO_TRANSFEREE = Student::ADMISSION_TYPE_TRANSFEREE;

    public const APPLIES_TO_VALUES = [self::APPLIES_TO_ALL, self::APPLIES_TO_NEW, self::APPLIES_TO_TRANSFEREE];

    public const TRANSACTION_ATTEMPTS = 3;

    public const USED_FLAG_ATTRIBUTE = 'student_requirements_exists';

    private const GRADE_LEVEL_TABLE = 'requirement_type_grade_level';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['name', 'code', 'description', 'applies_to', 'is_required', 'display_order'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'is_required' => true,
        'applies_to' => self::APPLIES_TO_ALL,
        'display_order' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_required' => 'boolean',
            'is_active' => 'boolean',
            'display_order' => 'integer',
        ];
    }

    /** @return BelongsToMany<GradeLevel, $this> */
    public function gradeLevels(): BelongsToMany
    {
        return $this->belongsToMany(GradeLevel::class, self::GRADE_LEVEL_TABLE)
            ->orderBy('grade_levels.sort_order')
            ->orderBy('grade_levels.id');
    }

    /** @return HasMany<StudentRequirement, $this> */
    public function studentRequirements(): HasMany
    {
        return $this->hasMany(StudentRequirement::class);
    }

    /** @param Builder<RequirementType> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('requirement_types.is_active', true);
    }

    /** @param Builder<RequirementType> $query */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('requirement_types.display_order')->orderBy('requirement_types.id');
    }

    /** @param Builder<RequirementType> $query */
    public function scopeWithSameName(Builder $query, string $name): void
    {
        $query->whereRaw('LOWER(name) = LOWER(?)', [$name]);
    }

    /** @param Builder<RequirementType> $query */
    public function scopeWithSameCode(Builder $query, string $code): void
    {
        $query->whereRaw('LOWER(code) = LOWER(?)', [$code]);
    }

    public function isUsed(): bool
    {
        // listRequirementTypes preloads the flag with withExists, so a list needs no query per row
        if (array_key_exists(self::USED_FLAG_ATTRIBUTE, $this->attributes)) {
            return (bool) $this->attributes[self::USED_FLAG_ATTRIBUTE];
        }

        return $this->studentRequirements()->exists();
    }

    public function isApplicableTo(string $admissionType, ?int $gradeLevelId): bool
    {
        if ($this->applies_to !== self::APPLIES_TO_ALL && $this->applies_to !== $admissionType) {
            return false;
        }

        if ($this->gradeLevels->isEmpty()) {
            return true;
        }

        return $gradeLevelId !== null && $this->gradeLevels->contains('id', $gradeLevelId);
    }
}
