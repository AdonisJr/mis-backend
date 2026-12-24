<?php

namespace App\Http\Resources;

use App\Models\Employee;
use App\Models\EmployeeChangeRequest;
use App\Support\SensitiveFieldFormatter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Employee
 */
class SelfProfileResource extends JsonResource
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
            'employee_no' => $this->employee_no,
            'last_name' => $this->last_name,
            'first_name' => $this->first_name,
            'middle_name' => $this->middle_name,
            'suffix' => $this->suffix,
            'department' => $this->department ? ['id' => $this->department->id, 'name' => $this->department->name] : null,
            'position' => $this->position ? ['id' => $this->position->id, 'title' => $this->position->title] : null,
            'employment_type' => $this->employment_type,
            'employment_status' => $this->employment_status,
            'hire_date' => $this->hire_date?->toDateString(),
            'regularization_date' => $this->regularization_date?->toDateString(),
            'sex' => $this->sex,
            'birth_date' => $this->birth_date?->toDateString(),
            'civil_status' => $this->civil_status,
            'address' => $this->address,
            'contact' => $this->contact,
            'personal_email' => $this->personal_email,
            'emergency_contact_name' => $this->emergency_contact_name,
            'emergency_contact_relationship' => $this->emergency_contact_relationship,
            'emergency_contact_number' => $this->emergency_contact_number,
            'tin' => SensitiveFieldFormatter::mask($this->tin),
            'sss_no' => SensitiveFieldFormatter::mask($this->sss_no),
            'philhealth_no' => SensitiveFieldFormatter::mask($this->philhealth_no),
            'pagibig_mid' => SensitiveFieldFormatter::mask($this->pagibig_mid),
            'is_department_head' => $this->isDepartmentHead(),
            'has_pending_change_request' => $this->changeRequests()->where('status', EmployeeChangeRequest::STATUS_PENDING)->exists(),
        ];
    }
}
