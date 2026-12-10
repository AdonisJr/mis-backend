<?php

namespace App\Http\Resources;

use App\Models\RequirementType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin RequirementType
 */
class RequirementTypeResource extends JsonResource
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
            'code' => $this->code,
            'description' => $this->description,
            'applies_to' => $this->applies_to,
            'grade_levels' => $this->gradeLevels
                ->map(fn ($gradeLevel) => ['id' => $gradeLevel->id, 'name' => $gradeLevel->name, 'stage' => $gradeLevel->stage])
                ->values(),
            'is_required' => $this->is_required,
            'is_active' => $this->is_active,
            'display_order' => $this->display_order,
            'is_used' => $this->isUsed(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
