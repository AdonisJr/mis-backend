<?php

namespace App\Http\Resources;

use App\Models\EmployeeChangeRequest;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployeeChangeRequest
 */
class EmployeeChangeRequestResource extends JsonResource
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
            'employee' => TimekeepingEmployeeResource::make($this->employee),
            'requested_values' => (object) $this->requested_values,
            'current_values' => (object) $this->employee->only($this->listRequestedFields()),
            'reason' => $this->reason,
            'status' => $this->status,
            'requested_by' => ['id' => $this->requestedBy->id, 'name' => $this->requestedBy->name],
            'decided_by' => $this->decidedBy ? ['id' => $this->decidedBy->id, 'name' => $this->decidedBy->name] : null,
            'decided_at' => $this->decided_at,
            'cancelled_at' => $this->cancelled_at,
            'can_decide' => $this->canDecide($request),
            'can_cancel' => $this->isPending() && $this->employee->user_id !== null && (int) $this->employee->user_id === $request->user()->id,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    private function canDecide(Request $request): bool
    {
        $user = $request->user();

        return $this->isPending()
            && $user->hasAnyRole(Role::HR_ROLES)
            && (int) $this->requested_by_user_id !== $user->id
            && (int) $this->employee->user_id !== $user->id;
    }
}
