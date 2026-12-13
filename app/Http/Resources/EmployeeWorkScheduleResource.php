<?php

namespace App\Http\Resources;

use App\Models\EmployeeWorkSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployeeWorkSchedule
 */
class EmployeeWorkScheduleResource extends JsonResource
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
            'work_schedule' => [
                'id' => $this->workSchedule->id,
                'name' => $this->workSchedule->name,
            ],
            'effective_from' => $this->effective_from->toDateString(),
            'created_at' => $this->created_at,
        ];
    }
}
