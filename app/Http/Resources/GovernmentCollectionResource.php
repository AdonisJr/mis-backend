<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\BuildsAssessmentSummaries;
use App\Models\GovernmentClaimLine;
use App\Models\GovernmentCollection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin GovernmentCollection */
class GovernmentCollectionResource extends JsonResource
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
            'collection_date' => $this->collection_date->toDateString(),
            'amount' => $this->amount,
            'reference_no' => $this->reference_no,
            'bank_account' => ['id' => $this->bankAccount->id, 'code' => $this->bankAccount->code, 'name' => $this->bankAccount->name],
            'remarks' => $this->remarks,
            'lines' => $this->lines->map(fn (GovernmentClaimLine $line) => ['claim_line_id' => $line->id, 'amount' => $line->pivot->amount])->values()->all(),
            'status' => $this->isVoided() ? GovernmentCollection::STATUS_VOIDED : GovernmentCollection::STATUS_VALID,
            'recorded_by' => $this->buildUserSummary($this->recorder),
            'created_at' => $this->created_at,
            'voided_at' => $this->voided_at,
            'voided_by' => $this->buildUserSummary($this->voider),
            'void_reason' => $this->void_reason,
            'can_void' => ! $this->isVoided(),
        ];
    }
}
