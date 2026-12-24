<?php

namespace App\Http\Resources;

use App\Models\LeaveRequest;
use Illuminate\Http\Request;

/**
 * @mixin LeaveRequest
 */
class OwnLeaveRequestResource extends LeaveRequestResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [...parent::toArray($request), 'can_cancel' => $this->isPending()];
    }
}
