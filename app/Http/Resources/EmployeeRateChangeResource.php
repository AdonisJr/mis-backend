<?php

namespace App\Http\Resources;

use App\Models\EmployeeRateChange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployeeRateChange
 */
class EmployeeRateChangeResource extends JsonResource
{
    /**
     * @return array{rate: string, pay_basis: string, effective_date: string}|null
     */
    public static function summarise(?EmployeeRateChange $rateChange): ?array
    {
        return $rateChange ? [
            'rate' => $rateChange->rate,
            'pay_basis' => $rateChange->pay_basis,
            'effective_date' => $rateChange->effective_date->toDateString(),
        ] : null;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'pay_basis' => $this->pay_basis,
            'rate' => $this->rate,
            'effective_date' => $this->effective_date->toDateString(),
            'reason' => $this->reason,
            'approved_by' => $this->approved_by,
            'recorded_by' => ['id' => $this->recordedBy->id, 'name' => $this->recordedBy->name],
            'created_at' => $this->created_at,
        ];
    }
}
