<?php

namespace App\Http\Resources;

use App\Models\BenefitPlan;
use Illuminate\Http\Request;

/**
 * @mixin BenefitPlan
 */
class BenefitPlanDetailResource extends BenefitPlanResource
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
            'rates' => BenefitPlanRateResource::collection($this->rates->reverse()->values()),
        ];
    }
}
