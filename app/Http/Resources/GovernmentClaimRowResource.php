<?php

namespace App\Http\Resources;

use App\Models\GovernmentClaim;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin GovernmentClaim */
class GovernmentClaimRowResource extends JsonResource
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
            'claim_number' => $this->claim_number,
            'school_year' => $this->schoolYear->only(['id', 'name']),
            'program' => $this->discountType->only(['id', 'name']),
            'claim_date' => $this->claim_date->toDateString(),
            'reference_no' => $this->reference_no,
            'status' => $this->status,
            'line_count' => $this->lines->count(),
            'claimed_total' => (string) $this->calculateClaimedTotal(),
            'collected_total' => (string) $this->calculateCollectedTotal(),
            'disallowed_total' => (string) $this->calculateDisallowedTotal(),
            'open_total' => (string) $this->calculateOpenTotal(),
            'submitted_at' => $this->submitted_at,
            'created_at' => $this->created_at,
        ];
    }
}
