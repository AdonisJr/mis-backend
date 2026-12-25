<?php

namespace App\Http\Resources;

use App\Models\ReviewCycle;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ReviewCycle
 */
class ReviewCycleResource extends JsonResource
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
            'name' => $this->name,
            'school_year' => ['id' => $this->schoolYear->id, 'name' => $this->schoolYear->name],
            'period' => $this->period,
            'start_date' => $this->start_date->toDateString(),
            'due_date' => $this->due_date->toDateString(),
            'status' => $this->status,
            'opened_at' => $this->opened_at,
            'closed_at' => $this->closed_at,
            'review_count' => $this->reviews_count,
            'submitted_count' => $this->submitted_reviews_count,
            'assignments' => $this->assignments->map(fn ($assignment) => [
                'id' => $assignment->id,
                'review_template' => ['id' => $assignment->template->id, 'name' => $assignment->template->name],
                'position' => ['id' => $assignment->position->id, 'title' => $assignment->position->title],
                'employment_type' => $assignment->employment_type,
            ])->all(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
