<?php

namespace App\Http\Resources;

use App\Models\DisbursementVoucherLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DisbursementVoucherLine */
class DisbursementVoucherLineResource extends JsonResource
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
            'account' => $this->account->only(['id', 'code', 'name', 'is_active']),
            'description' => $this->description,
            'amount' => $this->amount,
            'remittance_agency' => $this->remittance_agency,
            'remittance_month' => $this->remittance_month,
        ];
    }
}
