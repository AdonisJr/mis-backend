<?php

namespace App\Http\Resources;

use App\Models\Payee;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Payee */
class PayeeResource extends JsonResource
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
            'name' => $this->name,
            'tin' => $this->tin,
            'address' => $this->address,
            'contact_no' => $this->contact_no,
            'email' => $this->email,
            'default_expense_account' => $this->defaultExpenseAccount?->only(['id', 'code', 'name', 'is_active']),
            'is_active' => $this->is_active,
            'is_used' => $this->isUsed(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
