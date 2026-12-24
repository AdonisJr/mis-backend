<?php

namespace App\Http\Resources;

use App\Models\Interview;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Interview
 */
class InterviewResource extends JsonResource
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
            'application_id' => $this->application_id,
            'scheduled_at' => $this->scheduled_at->format('Y-m-d H:i'),
            'interviewers' => $this->interviewers,
            'notes' => $this->notes,
            'rating' => $this->rating,
            'recommendation' => $this->recommendation,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
