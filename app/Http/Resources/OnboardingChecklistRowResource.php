<?php

namespace App\Http\Resources;

use App\Models\EmployeeOnboardingChecklist;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployeeOnboardingChecklist
 */
class OnboardingChecklistRowResource extends JsonResource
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
            'employee' => $this->employee->describeBrief(),
            'template_name' => $this->template_name,
            'item_count' => $this->items_count,
            'pending_count' => $this->pending_items_count,
            'created_at' => $this->created_at,
        ];
    }
}
