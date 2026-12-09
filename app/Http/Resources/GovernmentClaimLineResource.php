<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\BuildsAssessmentSummaries;
use App\Models\GovernmentClaimLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin GovernmentClaimLine */
class GovernmentClaimLineResource extends JsonResource
{
    use BuildsAssessmentSummaries;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isClaimSubmitted = $this->claim->isSubmitted();

        return [
            'id' => $this->id,
            'student' => $this->buildStudentSummary($this->student),
            'assessment_id' => $this->assessment_id,
            'current_assessment_id' => $this->getCurrentAssessmentId(),
            'reference_no' => $this->reference_no,
            'claimed_amount' => $this->claimed_amount,
            'current_amount' => $this->getCurrentAmount(),
            'is_changed_after_claim' => $this->isChangedAfterClaim(),
            'status' => $this->status,
            'disallow_reason' => $this->disallow_reason,
            'disallowed_at' => $this->disallowed_at,
            'disallowed_by' => $this->buildUserSummary($this->disallower),
            'disallow_undo_reason' => $this->disallow_undo_reason,
            'can_disallow' => $isClaimSubmitted && $this->isOpen(),
            'can_undo_disallowance' => $isClaimSubmitted && $this->isDisallowed(),
        ];
    }
}
