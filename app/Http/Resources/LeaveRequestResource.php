<?php

namespace App\Http\Resources;

use App\Models\LeaveRequest;
use App\Support\TimekeepingDecisionAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin LeaveRequest
 */
class LeaveRequestResource extends JsonResource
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
            'leave_type' => LeaveTypeRefResource::make($this->leaveType),
            'start_date' => $this->start_date->toDateString(),
            'end_date' => $this->end_date->toDateString(),
            'half_day_portion' => $this->half_day_portion,
            'days' => $this->days,
            'days_by_year' => (object) $this->days_by_year,
            'is_confirmed' => $this->is_confirmed,
            'reason' => $this->reason,
            'status' => $this->status,
            'requested_by' => ['id' => $this->requestedBy->id, 'name' => $this->requestedBy->name],
            'decided_by' => $this->decidedBy ? ['id' => $this->decidedBy->id, 'name' => $this->decidedBy->name] : null,
            'decided_at' => $this->decided_at,
            'cancelled_by' => $this->cancelledBy ? ['id' => $this->cancelledBy->id, 'name' => $this->cancelledBy->name] : null,
            'cancelled_at' => $this->cancelled_at,
            'can_decide' => (new TimekeepingDecisionAccess($request->user()))->canDecide($this->resource),
            'can_cancel' => $this->isCancellableOn(CarbonImmutable::today()),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
