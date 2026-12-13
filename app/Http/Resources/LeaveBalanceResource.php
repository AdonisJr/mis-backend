<?php

namespace App\Http\Resources;

use App\Models\LeaveBalance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin LeaveBalance
 */
class LeaveBalanceResource extends JsonResource
{
    private string $pendingDays = '0.00';

    // the pending days come from one grouped query for the whole page, so a row never queries them itself
    public function includePending(string $pendingDays): static
    {
        $this->pendingDays = $pendingDays;

        return $this;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'leave_type' => LeaveTypeRefResource::make($this->leaveType),
            'year' => $this->year,
            'carried_in' => $this->carried_in,
            'accrued' => $this->accrued,
            'adjusted' => $this->adjusted,
            'used' => $this->used,
            'carried_out' => $this->carried_out,
            'expired' => $this->expired,
            'available' => (string) $this->findAvailable(),
            'pending' => $this->pendingDays,
            'updated_at' => $this->updated_at,
        ];
    }
}
