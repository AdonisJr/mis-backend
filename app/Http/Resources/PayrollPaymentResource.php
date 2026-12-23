<?php

namespace App\Http\Resources;

use App\Models\PayrollPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Expects bankAccount and recorder to be loaded.
 *
 * @mixin PayrollPayment
 */
class PayrollPaymentResource extends JsonResource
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
            'scope' => $this->scope,
            'payment_date' => $this->payment_date->toDateString(),
            'bank_account' => $this->bankAccount->only(['id', 'code', 'name']),
            'bank_reference' => $this->bank_reference,
            'line_count' => $this->line_count,
            'amount' => $this->amount,
            'recorded_by' => PayrollRunResource::describePerson($this->recorder),
            'created_at' => $this->created_at,
        ];
    }
}
