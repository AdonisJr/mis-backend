<?php

namespace App\Http\Resources;

use App\Models\TimeCorrection;
use App\Support\TimekeepingDecisionAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TimeCorrection
 */
class TimeCorrectionResource extends JsonResource
{
    private const TIME_LENGTH = 5;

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
            'date' => $this->date->toDateString(),
            'time_in' => $this->time_in === null ? null : substr($this->time_in, 0, self::TIME_LENGTH),
            'time_out' => $this->time_out === null ? null : substr($this->time_out, 0, self::TIME_LENGTH),
            'reason' => $this->reason,
            'status' => $this->status,
            'requested_by' => ['id' => $this->requestedBy->id, 'name' => $this->requestedBy->name],
            'decided_by' => $this->decidedBy ? ['id' => $this->decidedBy->id, 'name' => $this->decidedBy->name] : null,
            'decided_at' => $this->decided_at,
            'can_decide' => (new TimekeepingDecisionAccess($request->user()))->canDecide($this->resource),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
