<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\BuildsAssessmentSummaries;
use App\Models\BankDeposit;
use App\Models\CashierCloseout;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BankDeposit */
class BankDepositResource extends JsonResource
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
            'deposit_number' => $this->deposit_number,
            'deposit_date' => $this->deposit_date->toDateString(),
            'bank_account' => ['id' => $this->bankAccount->id, 'code' => $this->bankAccount->code, 'name' => $this->bankAccount->name],
            'slip_reference' => $this->slip_reference,
            'cash_amount' => $this->cash_amount,
            'check_amount' => $this->check_amount,
            'amount' => $this->amount,
            'remarks' => $this->remarks,
            'closeouts' => $this->buildCloseoutRows(),
            'status' => $this->isVoided() ? BankDeposit::STATUS_VOIDED : BankDeposit::STATUS_VALID,
            'recorded_by' => $this->buildUserSummary($this->recorder),
            'created_at' => $this->created_at,
            'voided_at' => $this->voided_at,
            'voided_by' => $this->buildUserSummary($this->voider),
            'void_reason' => $this->void_reason,
            'can_void' => ! $this->isVoided(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function buildCloseoutRows(): array
    {
        return $this->closeouts->map(fn (CashierCloseout $closeout) => [
            'id' => $closeout->id,
            'cashier' => $this->buildUserSummary($closeout->cashier),
            'business_date' => $closeout->business_date->toDateString(),
            'cash_amount' => $closeout->pivot->cash_amount,
            'check_amount' => $closeout->pivot->check_amount,
            'amount' => $closeout->pivot->amount,
        ])->values()->all();
    }
}
