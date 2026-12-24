<?php

namespace App\Http\Resources;

use App\Models\OnboardingChecklistTemplate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OnboardingChecklistTemplate
 */
class OnboardingTemplateResource extends JsonResource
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
            'is_default' => $this->is_default,
            'items' => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'label' => $item->label,
                'kind' => $item->kind,
                'document_type' => $item->documentType ? ['id' => $item->documentType->id, 'name' => $item->documentType->name] : null,
                'sort_order' => $item->sort_order,
            ])->all(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
