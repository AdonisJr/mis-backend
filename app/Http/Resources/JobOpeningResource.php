<?php

namespace App\Http\Resources;

use App\Models\JobOpening;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin JobOpening
 */
class JobOpeningResource extends JsonResource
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
            'position' => $this->position ? ['id' => $this->position->id, 'title' => $this->position->title] : null,
            'department' => $this->department ? ['id' => $this->department->id, 'name' => $this->department->name] : null,
            'slots' => $this->slots,
            'employment_type' => $this->employment_type,
            'description' => $this->description,
            'qualifications' => $this->qualifications,
            'requires_demo_teaching' => $this->requires_demo_teaching,
            'status' => $this->status,
            'opened_on' => $this->opened_on?->toDateString(),
            'closed_on' => $this->closed_on?->toDateString(),
            'application_count' => $this->applications_count,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
