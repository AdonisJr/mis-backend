<?php

namespace App\Http\Resources;

use App\Models\PerformanceReview;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * @mixin PerformanceReview
 */
class OwnPerformanceReviewResource extends PerformanceReviewDetailResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...Arr::except(parent::toArray($request), ['allowed_actions', 'events']),
            'can_acknowledge' => $this->status === PerformanceReview::STATUS_SUBMITTED,
        ];
    }
}
