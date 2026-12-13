<?php

namespace App\Http\Resources;

use App\Models\OvertimeRequest;
use Illuminate\Http\Request;

/**
 * @mixin OvertimeRequest
 */
class OvertimeRequestDetailResource extends OvertimeRequestResource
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
            'events' => TimekeepingEventResource::collection($this->events),
        ];
    }
}
