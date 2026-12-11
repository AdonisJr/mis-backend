<?php

namespace App\Http\Resources;

use App\Models\PagIbigContributionRate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PagIbigContributionRate
 */
class PagIbigContributionRateResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'low_salary_ceiling' => $this->low_salary_ceiling,
            'ee_low_rate_percent' => $this->ee_low_rate_percent,
            'ee_rate_percent' => $this->ee_rate_percent,
            'er_rate_percent' => $this->er_rate_percent,
            'max_fund_salary' => $this->max_fund_salary,
        ];
    }
}
