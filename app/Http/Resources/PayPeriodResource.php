<?php

namespace App\Http\Resources;

use App\Models\PayPeriod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PayPeriod
 */
class PayPeriodResource extends JsonResource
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
            'pay_schedule_id' => $this->pay_schedule_id,
            'start_date' => $this->start_date->toDateString(),
            'end_date' => $this->end_date->toDateString(),
            'pay_date' => $this->pay_date->toDateString(),
            'cutoff_index' => $this->cutoff_index,
            'status' => $this->status,
            'created_at' => $this->created_at,
        ];
    }
}
