<?php

namespace App\Http\Resources;

use App\Models\BenefitPlanRate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BenefitPlanRate
 */
class BenefitPlanRateResource extends JsonResource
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
            'effective_from' => $this->effective_from->toDateString(),
            'member_premium' => $this->member_premium,
            'dependent_premium' => $this->dependent_premium,
            'employer_share_percent' => $this->employer_share_percent,
            'employee_share_percent' => $this->employee_share_percent,
            'created_at' => $this->created_at,
        ];
    }
}
