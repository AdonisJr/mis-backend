<?php

namespace App\Http\Resources;

use App\Models\EmploymentContract;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmploymentContract
 */
class EmploymentContractResource extends JsonResource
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
            'employee' => [
                'id' => $this->employee->id,
                'employee_no' => $this->employee->employee_no,
                'first_name' => $this->employee->first_name,
                'last_name' => $this->employee->last_name,
                'employment_status' => $this->employee->employment_status,
            ],
            'contract_type' => $this->contract_type,
            'position' => $this->position ? ['id' => $this->position->id, 'title' => $this->position->title] : null,
            'start_date' => $this->start_date->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'rate_at_signing' => $this->rate_at_signing,
            'remarks' => $this->remarks,
            'file_name' => $this->file_name,
            'file_mime' => $this->file_mime,
            'file_size' => $this->file_size,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
