<?php

namespace App\Models;

use Database\Factories\ReviewTemplateCriterionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewTemplateCriterion extends Model
{
    /** @use HasFactory<ReviewTemplateCriterionFactory> */
    use HasFactory;

    protected $table = 'review_template_criteria';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['description', 'weight', 'sort_order'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'weight' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<ReviewTemplateSection, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(ReviewTemplateSection::class, 'review_template_section_id');
    }
}
