<?php

namespace App\Http\Resources;

use App\Models\BenefitPlan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BenefitPlan
 */
class BenefitPlanResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $currentRate = $this->resource->findRateOn(today());

        return [
            'id' => $this->id,
            'type' => $this->type,
            'provider' => $this->provider,
            'name' => $this->name,
            'coverage_period' => $this->coverage_period,
            'eligible_employment_types' => $this->eligible_employment_types,
            'min_service_months' => $this->min_service_months,
            'is_active' => $this->is_active,
            'current_rate' => $currentRate === null ? null : BenefitPlanRateResource::make($currentRate),
            'active_enrollment_count' => (int) $this->active_enrollment_count,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
