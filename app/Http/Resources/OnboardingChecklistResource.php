<?php

namespace App\Http\Resources;

use App\Models\EmployeeOnboardingChecklist;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployeeOnboardingChecklist
 */
class OnboardingChecklistResource extends JsonResource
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
            'employee_id' => $this->employee_id,
            'template_name' => $this->template_name,
            'pending_count' => $this->countPending(),
            'items' => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'label' => $item->label,
                'kind' => $item->kind,
                'document_type' => $item->documentType ? ['id' => $item->documentType->id, 'name' => $item->documentType->name] : null,
                'sort_order' => $item->sort_order,
                'is_done' => $item->is_done,
                'done_on' => $item->done_on?->toDateString(),
                'done_by' => $item->doneBy ? ['id' => $item->doneBy->id, 'name' => $item->doneBy->name] : null,
            ])->all(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
