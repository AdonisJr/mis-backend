<?php

namespace App\Http\Resources;

use App\Models\EmployeeChangeRequest;
use Illuminate\Http\Request;

/**
 * @mixin EmployeeChangeRequest
 */
class EmployeeChangeRequestDetailResource extends EmployeeChangeRequestResource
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
