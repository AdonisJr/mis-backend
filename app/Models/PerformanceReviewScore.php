<?php

namespace App\Models;

use Database\Factories\PerformanceReviewScoreFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PerformanceReviewScore extends Model
{
    /** @use HasFactory<PerformanceReviewScoreFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['review_template_criterion_id', 'score', 'comment'];

    /** @return BelongsTo<PerformanceReview, $this> */
    public function review(): BelongsTo
    {
        return $this->belongsTo(PerformanceReview::class, 'performance_review_id');
    }

    /** @return BelongsTo<ReviewTemplateCriterion, $this> */
    public function criterion(): BelongsTo
    {
        return $this->belongsTo(ReviewTemplateCriterion::class, 'review_template_criterion_id');
    }
}
