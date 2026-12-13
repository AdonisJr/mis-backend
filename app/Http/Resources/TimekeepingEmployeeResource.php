<?php

namespace App\Http\Resources;

use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Employee
 */
class TimekeepingEmployeeResource extends JsonResource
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
            'department' => $this->department ? ['id' => $this->department->id, 'name' => $this->department->name] : null,
        ];
    }
}
