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
    /** @return array<string, mixed> the period keys the timekeeping endpoints share */
    public static function summarise(PayPeriod $payPeriod): array
    {
        return [
            'id' => $payPeriod->id,
            'pay_schedule_id' => $payPeriod->pay_schedule_id,
            'start_date' => $payPeriod->start_date->toDateString(),
            'end_date' => $payPeriod->end_date->toDateString(),
            'pay_date' => $payPeriod->pay_date->toDateString(),
            'status' => $payPeriod->status,
        ];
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
