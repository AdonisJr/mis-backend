<?php

namespace App\Http\Resources;

use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The data a Certificate of Employment prints: no pay figures and no separation reason.
 *
 * @mixin Employee
 */
class CertificateOfEmploymentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'employee_no' => $this->employee_no,
            'last_name' => $this->last_name,
            'first_name' => $this->first_name,
            'middle_name' => $this->middle_name,
            'suffix' => $this->suffix,
            'position_title' => $this->position?->title,
            'department_name' => $this->department?->name,
            'employment_type' => $this->employment_type,
            'employment_status' => $this->employment_status,
            'hire_date' => $this->hire_date?->toDateString(),
            'separation_date' => $this->separation_date?->toDateString(),
            'issue_date' => today()->toDateString(),
        ];
    }
}
