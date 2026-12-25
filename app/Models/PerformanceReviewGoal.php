<?php

namespace App\Models;

use Database\Factories\PerformanceReviewGoalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PerformanceReviewGoal extends Model
{
    /** @use HasFactory<PerformanceReviewGoalFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['body', 'sort_order'];

    /** @return BelongsTo<PerformanceReview, $this> */
    public function review(): BelongsTo
    {
        return $this->belongsTo(PerformanceReview::class, 'performance_review_id');
    }
}
