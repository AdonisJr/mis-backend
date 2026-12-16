<?php

namespace App\Http\Resources;

use App\Models\PayrollRunAdjustment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PayrollRunAdjustment
 */
class PayrollAdjustmentResource extends JsonResource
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
            'payroll_run_id' => $this->payroll_run_id,
            'employee' => new TimekeepingEmployeeResource($this->employee),
            'pay_item_type' => [
                'id' => $this->payItemType->id,
                'kind' => $this->payItemType->kind,
                'code' => $this->payItemType->code,
                'name' => $this->payItemType->name,
            ],
            'amount' => $this->amount,
            'reason' => $this->reason,
            'created_by' => PayrollRunResource::describePerson($this->creator),
            'updated_by' => PayrollRunResource::describePerson($this->updater),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
