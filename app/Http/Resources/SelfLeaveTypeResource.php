<?php

namespace App\Http\Resources;

use App\Models\LeaveType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin LeaveType
 */
class SelfLeaveTypeResource extends JsonResource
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
            'code' => $this->code,
            'name' => $this->name,
            'is_paid' => $this->is_paid,
            'is_half_day_allowed' => $this->is_half_day_allowed,
            'requires_confirmation' => $this->requires_confirmation,
            'max_days_per_request' => $this->max_days_per_request,
        ];
    }
}
