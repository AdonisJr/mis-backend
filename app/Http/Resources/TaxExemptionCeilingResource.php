<?php

namespace App\Http\Resources;

use App\Models\TaxExemptionCeiling;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TaxExemptionCeiling
 */
class TaxExemptionCeilingResource extends JsonResource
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
            'key' => $this->key,
            'amount' => $this->amount,
            'effective_from' => $this->effective_from->toDateString(),
            'is_in_force' => $this->isInForce(),
            'created_by' => PayrollRunResource::describePerson($this->creator),
            'created_at' => $this->created_at,
        ];
    }
}
