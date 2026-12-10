<?php

namespace App\Http\Resources;

use App\Models\DisbursementVoucher;
use App\Support\AccountBalanceCalculator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DisbursementVoucher */
class DisbursementVoucherRowResource extends JsonResource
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
            'voucher_number' => $this->voucher_number,
            'status' => $this->status,
            'voucher_date' => $this->voucher_date->toDateString(),
            'payee' => $this->payee->only(['id', 'name']),
            'particulars' => $this->particulars,
            'payment_method' => $this->payment_method,
            'source_account' => $this->sourceAccount->only(['id', 'code', 'name']),
            'gross_amount' => AccountBalanceCalculator::formatAmount($this->calculateGrossAmount()),
            'withholding_tax_amount' => $this->withholding_tax_amount,
            'net_amount' => AccountBalanceCalculator::formatAmount($this->calculateNetAmount()),
            'release_date' => $this->release_date?->toDateString(),
            'created_at' => $this->created_at,
        ];
    }
}
