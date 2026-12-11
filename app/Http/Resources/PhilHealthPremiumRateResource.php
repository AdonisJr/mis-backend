<?php

namespace App\Http\Resources;

use App\Models\PhilHealthPremiumRate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PhilHealthPremiumRate
 */
class PhilHealthPremiumRateResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'rate_percent' => $this->rate_percent,
            'income_floor' => $this->income_floor,
            'income_ceiling' => $this->income_ceiling,
        ];
    }
}
