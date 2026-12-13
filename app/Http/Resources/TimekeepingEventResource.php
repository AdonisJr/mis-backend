<?php

namespace App\Http\Resources;

use App\Models\LeaveRequestEvent;
use App\Models\OvertimeRequestEvent;
use App\Models\TimeCorrectionEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TimeCorrectionEvent|OvertimeRequestEvent|LeaveRequestEvent
 */
class TimekeepingEventResource extends JsonResource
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
            'action' => $this->action,
            'from_status' => $this->from_status,
            'to_status' => $this->to_status,
            'payload' => $this->resource instanceof LeaveRequestEvent ? $this->buildJsonPayload() : $this->payload,
            'actor' => ['id' => $this->user->id, 'name' => $this->user->name],
            'created_at' => $this->created_at,
        ];
    }
}
