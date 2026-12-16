<?php

namespace App\Http\Resources;

use App\Models\EmployeeRecurringItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployeeRecurringItem
 */
class EmployeeRecurringItemResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $lockedThrough = $this->findLockedThrough();

        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'pay_item_type' => [
                'id' => $this->payItemType->id,
                'kind' => $this->payItemType->kind,
                'code' => $this->payItemType->code,
                'name' => $this->payItemType->name,
            ],
            'amount' => $this->amount,
            'amount_basis' => $this->amount_basis,
            'start_date' => $this->start_date->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'cutoff' => $this->cutoff,
            'is_locked' => $lockedThrough !== null,
            'min_end_date' => $lockedThrough,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
