<?php

namespace App\Http\Resources;

use App\Models\LeaveBalanceEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin LeaveBalanceEntry
 */
class LeaveBalanceEntryResource extends JsonResource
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
            'entry_type' => $this->entry_type,
            'entry_key' => $this->entry_key,
            'amount' => $this->amount,
            'reason' => $this->reason,
            'leave_request_id' => $this->leave_request_id,
            'actor' => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name] : null,
            'created_at' => $this->created_at,
        ];
    }
}
