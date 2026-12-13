<?php

namespace App\Http\Resources;

use App\Models\TimeCorrection;
use Illuminate\Http\Request;

/**
 * @mixin TimeCorrection
 */
class TimeCorrectionDetailResource extends TimeCorrectionResource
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
