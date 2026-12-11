<?php

namespace App\Http\Resources;

use App\Models\WithholdingTaxBracket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WithholdingTaxBracket
 */
class WithholdingTaxBracketResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'frequency' => $this->frequency,
            'range_from' => $this->range_from,
            'range_to' => $this->range_to,
            'base_tax' => $this->base_tax,
            'rate_percent' => $this->rate_percent,
            'excess_over' => $this->excess_over,
        ];
    }
}
