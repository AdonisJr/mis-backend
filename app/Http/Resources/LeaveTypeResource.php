<?php

namespace App\Http\Resources;

use App\Models\LeaveType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin LeaveType
 */
class LeaveTypeResource extends JsonResource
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
            'code' => $this->code,
            'name' => $this->name,
            'is_paid' => $this->is_paid,
            'is_cash_convertible' => $this->is_cash_convertible,
            'is_half_day_allowed' => $this->is_half_day_allowed,
            'requires_confirmation' => $this->requires_confirmation,
            'eligible_sex' => $this->eligible_sex,
            'eligible_employment_types' => $this->eligible_employment_types,
            'min_service_months' => $this->min_service_months,
            'accrual_method' => $this->accrual_method,
            'accrual_days' => $this->accrual_days,
            'accrual_cap_days' => $this->accrual_cap_days,
            'accrual_starts_on' => $this->accrual_starts_on->toDateString(),
            'accrued_through' => $this->accrued_through?->toDateString(),
            'is_carry_over_allowed' => $this->is_carry_over_allowed,
            'carry_over_max_days' => $this->carry_over_max_days,
            'carry_over_expiry_months' => $this->carry_over_expiry_months,
            'max_days_per_request' => $this->max_days_per_request,
            'is_active' => $this->is_active,
            'is_statutory' => $this->is_statutory,
            'is_used' => $this->isUsed(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
