<?php

namespace App\Http\Resources;

use App\Models\PayItemType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PayItemType
 */
class PayItemTypeResource extends JsonResource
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
            'kind' => $this->kind,
            'code' => $this->code,
            'name' => $this->name,
            'taxable' => $this->taxable,
            'is_thirteenth_month_basic' => $this->is_thirteenth_month_basic,
            'is_sss_base' => $this->is_sss_base,
            'is_philhealth_base' => $this->is_philhealth_base,
            'is_pagibig_base' => $this->is_pagibig_base,
            'account' => [
                'id' => $this->account->id,
                'code' => $this->account->code,
                'name' => $this->account->name,
                'type' => $this->account->type,
            ],
            'is_system' => $this->is_system,
            'is_used' => $this->isUsed(),
            'is_loan_eligible' => $this->isLoanEligible(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
