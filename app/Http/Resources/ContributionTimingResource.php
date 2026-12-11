<?php

namespace App\Http\Resources;

use App\Models\ContributionTiming;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ContributionTiming
 */
class ContributionTimingResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'contribution' => $this->contribution,
            'timing' => $this->timing,
            'updated_at' => $this->updated_at,
        ];
    }
}
