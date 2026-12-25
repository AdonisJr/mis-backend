<?php

namespace App\Http\Resources;

use App\Models\ClassroomObservation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ClassroomObservation
 */
class ClassroomObservationResource extends JsonResource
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
            'observed_on' => $this->observed_on->toDateString(),
            'observer_name' => $this->observer_name,
            'class_label' => $this->class_label,
            'score' => $this->score,
            'notes' => $this->notes,
            'recorded_by' => ['id' => $this->recordedBy->id, 'name' => $this->recordedBy->name],
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
