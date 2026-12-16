<?php

namespace App\Http\Resources;

use App\Models\LeaveRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin LeaveRequest
 */
class LeaveCalendarEntryResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'leave_request_id' => $this->id,
            'employee' => TimekeepingEmployeeResource::make($this->employee),
            'leave_type' => LeaveTypeRefResource::make($this->leaveType),
            'half_day_portion' => $this->half_day_portion,
        ];
    }
}
