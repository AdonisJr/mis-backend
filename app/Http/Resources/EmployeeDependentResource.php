<?php

namespace App\Http\Resources;

use App\Models\EmployeeDependent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployeeDependent
 */
class EmployeeDependentResource extends JsonResource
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
            'employee_id' => $this->employee_id,
            'last_name' => $this->last_name,
            'first_name' => $this->first_name,
            'middle_name' => $this->middle_name,
            'relationship' => $this->relationship,
            'birth_date' => $this->birth_date->toDateString(),
            'sex' => $this->sex,
            'is_pwd' => $this->is_pwd,
            'is_covered' => (bool) $this->active_enrollments_exists,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
