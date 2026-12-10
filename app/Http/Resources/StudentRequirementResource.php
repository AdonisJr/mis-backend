<?php

namespace App\Http\Resources;

use App\Models\StudentRequirement;
use App\Models\StudentRequirementEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Wraps a saved record, or an unsaved one standing in for an item nobody has touched yet.
 * Needs requirementType, receivedBy and events.user loaded.
 *
 * @mixin StudentRequirement
 */
class StudentRequirementResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'requirement_type' => $this->buildTypeSummary(),
            'status' => $this->status,
            'date_submitted' => $this->date_submitted?->toDateString(),
            'received_by' => $this->receivedBy ? ['id' => $this->receivedBy->id, 'name' => $this->receivedBy->name] : null,
            'remarks' => $this->remarks,
            'is_original' => $this->is_original,
            'file' => $this->buildFileSummary(),
            'history' => $this->exists ? $this->events->map(fn (StudentRequirementEvent $event) => $this->buildEventSummary($event))->values() : [],
            'updated_at' => $this->exists ? $this->updated_at : null,
        ];
    }

    private function buildTypeSummary(): array
    {
        return [
            'id' => $this->requirementType->id,
            'name' => $this->requirementType->name,
            'code' => $this->requirementType->code,
            'description' => $this->requirementType->description,
            'applies_to' => $this->requirementType->applies_to,
            'is_required' => $this->requirementType->is_required,
            'display_order' => $this->requirementType->display_order,
        ];
    }

    private function buildFileSummary(): ?array
    {
        if ($this->file_name === null) {
            return null;
        }

        return ['name' => $this->file_name, 'mime' => $this->file_mime, 'size' => $this->file_size, 'uploaded_at' => $this->file_uploaded_at];
    }

    private function buildEventSummary(StudentRequirementEvent $event): array
    {
        return [
            'id' => $event->id,
            'old_status' => $event->old_status,
            'new_status' => $event->new_status,
            'changed_fields' => $event->changed_fields,
            'user' => ['id' => $event->user->id, 'name' => $event->user->name],
            'created_at' => $event->created_at,
        ];
    }
}
