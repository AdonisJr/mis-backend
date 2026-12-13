<?php

namespace App\Http\Resources;

use App\Models\LeaveBalance;
use Illuminate\Http\Request;

/**
 * @mixin LeaveBalance
 */
class LeaveBalanceDetailResource extends LeaveBalanceResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'employee' => TimekeepingEmployeeResource::make($this->employee),
            'entries' => LeaveBalanceEntryResource::collection($this->entries),
        ];
    }
}
