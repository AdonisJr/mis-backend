<?php

namespace App\Models;

use Database\Factories\ReviewTemplateFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class ReviewTemplate extends Model
{
    /** @use HasFactory<ReviewTemplateFactory> */
    use HasFactory;

    public const SCALE_SIZE = 5;

    public const REVIEWS_FLAG_ATTRIBUTE = 'reviews_exists';

    public const DUPLICATE_NAME_MESSAGE = 'A review template with this name already exists.';

    public const FROZEN_MESSAGE = 'The template is used by review cycles and cannot change. Copy it to make changes.';

    public const MAPPED_MESSAGE = 'The template is mapped in a review cycle and cannot be deleted.';

    public const WEIGHT_TOTAL_MESSAGE = 'The criteria weights must total 100. They total %s.';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['name', 'applies_to', 'scale_labels', 'has_observations'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'has_observations' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scale_labels' => 'array',
            'has_observations' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<ReviewTemplateSection, $this> */
    public function sections(): HasMany
    {
        return $this->hasMany(ReviewTemplateSection::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasManyThrough<ReviewTemplateCriterion, ReviewTemplateSection, $this> */
    public function criteria(): HasManyThrough
    {
        return $this->hasManyThrough(ReviewTemplateCriterion::class, ReviewTemplateSection::class);
    }

    /** @return HasMany<PerformanceReview, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(PerformanceReview::class);
    }

    /** @return HasMany<ReviewCycleTemplate, $this> */
    public function cycleTemplates(): HasMany
    {
        return $this->hasMany(ReviewCycleTemplate::class);
    }

    /** @param Builder<ReviewTemplate> $query */
    public function scopeWithSameName(Builder $query, string $name): void
    {
        $query->whereRaw('LOWER(name) = LOWER(?)', [$name]);
    }

    // frozen once a cycle has generated reviews; the list preloads the flag with withExists
    public function isFrozen(): bool
    {
        if (array_key_exists(self::REVIEWS_FLAG_ATTRIBUTE, $this->attributes)) {
            return (bool) $this->attributes[self::REVIEWS_FLAG_ATTRIBUTE];
        }

        return $this->reviews()->exists();
    }

    public function isMapped(): bool
    {
        return $this->cycleTemplates()->exists();
    }
}
