<?php

namespace App\Http\Resources;

use App\Models\Employee;
use App\Support\SensitiveFieldFormatter;
use Illuminate\Http\Request;

/**
 * @mixin Employee
 */
class HrEmployeeResource extends HrEmployeeRowResource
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
            'sex' => $this->sex,
            'birth_date' => $this->birth_date?->toDateString(),
            'civil_status' => $this->civil_status,
            'address' => $this->address,
            'contact' => $this->contact,
            'personal_email' => $this->personal_email,
            'emergency_contact_name' => $this->emergency_contact_name,
            'emergency_contact_relationship' => $this->emergency_contact_relationship,
            'emergency_contact_number' => $this->emergency_contact_number,
            'regularization_date' => $this->regularization_date?->toDateString(),
            'separation_date' => $this->separation_date?->toDateString(),
            'separation_reason' => $this->separation_reason,
            'tin' => SensitiveFieldFormatter::mask($this->tin),
            'sss_no' => SensitiveFieldFormatter::mask($this->sss_no),
            'philhealth_no' => SensitiveFieldFormatter::mask($this->philhealth_no),
            'pagibig_mid' => SensitiveFieldFormatter::mask($this->pagibig_mid),
            'is_substituted_filing' => $this->is_substituted_filing,
            'is_minimum_wage_earner' => $this->is_minimum_wage_earner,
            'pay_basis' => $this->pay_basis,
            'current_rate' => EmployeeRateChangeResource::summarise($this->findCurrentRateChange()),
            'payment_method' => $this->payment_method,
            'bank_name' => $this->bank_name,
            'bank_account_no' => SensitiveFieldFormatter::mask($this->bank_account_no),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
