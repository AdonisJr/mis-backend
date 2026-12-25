<?php

namespace App\Http\Resources;

use App\Models\ReviewTemplate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ReviewTemplate
 */
class ReviewTemplateResource extends JsonResource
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
            'applies_to' => $this->applies_to,
            'scale_labels' => $this->scale_labels,
            'has_observations' => $this->has_observations,
            'is_active' => $this->is_active,
            'is_frozen' => $this->isFrozen(),
            'sections' => $this->sections->map(fn ($section) => [
                'id' => $section->id,
                'title' => $section->title,
                'sort_order' => $section->sort_order,
                'criteria' => $section->criteria->map(fn ($criterion) => [
                    'id' => $criterion->id,
                    'description' => $criterion->description,
                    'weight' => $criterion->weight,
                    'sort_order' => $criterion->sort_order,
                ])->all(),
            ])->all(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
