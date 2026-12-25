<?php

namespace App\Models;

use Database\Factories\ReviewTemplateSectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReviewTemplateSection extends Model
{
    /** @use HasFactory<ReviewTemplateSectionFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['title', 'sort_order'];

    /** @return BelongsTo<ReviewTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(ReviewTemplate::class, 'review_template_id');
    }

    /** @return HasMany<ReviewTemplateCriterion, $this> */
    public function criteria(): HasMany
    {
        return $this->hasMany(ReviewTemplateCriterion::class)->orderBy('sort_order')->orderBy('id');
    }
}
