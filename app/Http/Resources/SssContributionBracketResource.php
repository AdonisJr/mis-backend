<?php

namespace App\Http\Resources;

use App\Models\SssContributionBracket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SssContributionBracket
 */
class SssContributionBracketResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'range_from' => $this->range_from,
            'range_to' => $this->range_to,
            'msc' => $this->msc,
            'ee_share' => $this->ee_share,
            'er_share' => $this->er_share,
            'ec' => $this->ec,
            'mpf_ee' => $this->mpf_ee,
            'mpf_er' => $this->mpf_er,
        ];
    }
}
