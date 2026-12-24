<?php

namespace App\Http\Resources;

use App\Models\ApplicationStageEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ApplicationStageEvent
 */
class ApplicationStageEventResource extends JsonResource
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
            'from_stage' => $this->from_stage,
            'to_stage' => $this->to_stage,
            'note' => $this->note,
            'actor' => ['id' => $this->user->id, 'name' => $this->user->name],
            'created_at' => $this->created_at,
        ];
    }
}
