<?php

namespace App\Http\Resources;

use App\Models\PayrollRunItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PayrollRunItem
 */
class PayrollRunItemResource extends JsonResource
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
            'source' => $this->source,
            'code' => $this->code,
            'name' => $this->name,
            'taxable' => $this->taxable,
            'quantity' => $this->quantity,
            'unit' => $this->unit,
            'rate' => $this->rate,
            'amount' => $this->amount,
            'deferred_amount' => $this->deferred_amount,
            'remarks' => $this->remarks,
        ];
    }
}
