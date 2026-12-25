<?php

namespace App\Http\Resources;

use App\Models\PerformanceReview;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PerformanceReview
 */
class PerformanceReviewResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'cycle' => [
                'id' => $this->cycle->id,
                'name' => $this->cycle->name,
                'period' => $this->cycle->period,
                'start_date' => $this->cycle->start_date->toDateString(),
                'status' => $this->cycle->status,
            ],
            'employee' => $this->employee->describeBrief(),
            'reviewer' => $this->reviewer ? [
                'id' => $this->reviewer->id,
                'employee_no' => $this->reviewer->employee_no,
                'last_name' => $this->reviewer->last_name,
                'first_name' => $this->reviewer->first_name,
            ] : null,
            'template' => ['id' => $this->template->id, 'name' => $this->template->name],
            'status' => $this->status,
            'overall_score' => $this->overall_score,
            'rating_label' => $this->rating_label,
            'submitted_at' => $this->submitted_at,
            'acknowledged_at' => $this->acknowledged_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
