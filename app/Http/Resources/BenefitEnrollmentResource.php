<?php

namespace App\Http\Resources;

use App\Models\BenefitEnrollment;
use App\Models\EmployeeDependent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BenefitEnrollment
 */
class BenefitEnrollmentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $shares = $this->resource->calculateShares();

        return [
            'id' => $this->id,
            'employee' => $this->employee->describeBrief(),
            'benefit_plan' => [...$this->plan->describeRef(), 'is_active' => $this->plan->is_active],
            'member_no' => $this->member_no,
            'effective_date' => $this->effective_date->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'status' => $this->status,
            'covered_dependents' => $this->dependents->map(fn (EmployeeDependent $dependent) => $dependent->describeCovered())->values()->all(),
            'dependent_count' => $this->dependents->count(),
            'share_date' => $this->resource->findShareDate()->toDateString(),
            'monthly_premium' => $shares['monthly_premium'] ?? null,
            'employee_share' => $shares['employee_share'] ?? null,
            'employer_share' => $shares['employer_share'] ?? null,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
