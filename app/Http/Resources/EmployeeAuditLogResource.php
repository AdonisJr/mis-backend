<?php

namespace App\Http\Resources;

use App\Models\EmployeeAuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployeeAuditLog
 */
class EmployeeAuditLogResource extends JsonResource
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
            'employee' => $this->employee ? [
                'id' => $this->employee->id,
                'employee_no' => $this->employee->employee_no,
                'first_name' => $this->employee->first_name,
                'last_name' => $this->employee->last_name,
            ] : null,
            'actor' => ['id' => $this->actor->id, 'name' => $this->actor->name],
            'action' => $this->action,
            'changed_fields' => $this->changed_fields,
            'ip_address' => $this->ip_address,
            'created_at' => $this->created_at,
        ];
    }
}
