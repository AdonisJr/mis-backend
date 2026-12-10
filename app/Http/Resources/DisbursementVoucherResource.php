<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\BuildsAssessmentSummaries;
use App\Models\DisbursementVoucher;
use App\Models\Role;
use App\Support\AccountBalanceCalculator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DisbursementVoucher */
class DisbursementVoucherResource extends JsonResource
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
            'voucher_number' => $this->voucher_number,
            'status' => $this->status,
            'voucher_date' => $this->voucher_date->toDateString(),
            'payee' => $this->payee->only(['id', 'name', 'tin', 'is_active']),
            'particulars' => $this->particulars,
            'reference_no' => $this->reference_no,
            'payment_method' => $this->payment_method,
            'source_account' => $this->sourceAccount->only(['id', 'code', 'name', 'is_active']),
            'lines' => DisbursementVoucherLineResource::collection($this->lines)->resolve(),
            'gross_amount' => AccountBalanceCalculator::formatAmount($this->calculateGrossAmount()),
            'withholding_tax_amount' => $this->withholding_tax_amount,
            'atc_code' => $this->atc_code,
            'net_amount' => AccountBalanceCalculator::formatAmount($this->calculateNetAmount()),
            'check_number' => $this->check_number,
            'check_date' => $this->check_date?->toDateString(),
            'bank_reference' => $this->bank_reference,
            'release_date' => $this->release_date?->toDateString(),
            'prepared_by' => $this->buildUserSummary($this->preparer),
            'created_at' => $this->created_at,
            'approved_by' => $this->buildUserSummary($this->approver),
            'approved_at' => $this->approved_at,
            'released_by' => $this->buildUserSummary($this->releaser),
            'released_at' => $this->released_at,
            'cancelled_by' => $this->buildUserSummary($this->canceller),
            'cancelled_at' => $this->cancelled_at,
            'voided_by' => $this->buildUserSummary($this->voider),
            'voided_at' => $this->voided_at,
            'void_reason' => $this->void_reason,
            'can_edit' => $this->isDraft(),
            'can_approve' => $this->isDraft() && $this->isApprovableBy($request),
            'can_release' => $this->isApproved(),
            'can_cancel' => $this->isCancellable(),
            'can_void' => $this->isReleased(),
        ];
    }

    private function isApprovableBy(Request $request): bool
    {
        $viewer = $request->user();

        return $viewer->hasRole(Role::ADMIN) && (int) $viewer->id !== $this->prepared_by;
    }
}
