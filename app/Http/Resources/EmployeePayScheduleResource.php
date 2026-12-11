<?php

namespace App\Http\Resources;

use App\Models\EmployeePaySchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployeePaySchedule
 */
class EmployeePayScheduleResource extends JsonResource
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
            'pay_schedule' => [
                'id' => $this->paySchedule->id,
                'name' => $this->paySchedule->name,
                'frequency' => $this->paySchedule->frequency,
            ],
            'effective_from' => $this->effective_from->toDateString(),
            'created_at' => $this->created_at,
        ];
    }
}
