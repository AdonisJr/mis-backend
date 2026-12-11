<?php

namespace App\Http\Resources;

use App\Models\EmployeeLoan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployeeLoan
 */
class EmployeeLoanResource extends JsonResource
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
            'employee_id' => $this->employee_id,
            'pay_item_type' => [
                'id' => $this->payItemType->id,
                'kind' => $this->payItemType->kind,
                'code' => $this->payItemType->code,
                'name' => $this->payItemType->name,
            ],
            'principal' => $this->principal,
            'amortization' => $this->amortization,
            'start_date' => $this->start_date->toDateString(),
            'number_of_payments' => $this->countPayments(),
            'remaining_payments' => $this->countRemainingPayments(),
            'balance' => $this->balance,
            'status' => $this->status,
            'is_editable' => $this->isEditable(),
            'cancelled_at' => $this->cancelled_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
