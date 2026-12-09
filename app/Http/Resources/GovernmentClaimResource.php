<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\BuildsAssessmentSummaries;
use App\Models\GovernmentClaim;
use App\Models\GovernmentClaimLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin GovernmentClaim */
class GovernmentClaimResource extends JsonResource
{
    use BuildsAssessmentSummaries;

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
            'remarks' => $this->remarks,
            'status' => $this->status,
            'line_count' => $this->lines->count(),
            'claimed_total' => (string) $this->calculateClaimedTotal(),
            'collected_total' => (string) $this->calculateCollectedTotal(),
            'disallowed_total' => (string) $this->calculateDisallowedTotal(),
            'open_total' => (string) $this->calculateOpenTotal(),
            'has_changed_lines' => $this->lines->contains(fn (GovernmentClaimLine $line) => $line->isChangedAfterClaim()),
            'lines' => GovernmentClaimLineResource::collection($this->lines),
            'collections' => GovernmentCollectionResource::collection($this->collections),
            'created_by' => $this->buildUserSummary($this->creator),
            'created_at' => $this->created_at,
            'submitted_at' => $this->submitted_at,
            'submitted_by' => $this->buildUserSummary($this->submitter),
            'settled_at' => $this->settled_at,
            'cancelled_at' => $this->cancelled_at,
            'cancelled_by' => $this->buildUserSummary($this->canceller),
            'can_edit_lines' => $this->isDraft(),
            'can_submit' => $this->isDraft(),
            'can_cancel' => $this->isDraft(),
            'can_record_collection' => $this->isSubmitted(),
            'can_disallow_lines' => $this->isSubmitted(),
        ];
    }
}
