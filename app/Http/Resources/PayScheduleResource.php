<?php

namespace App\Http\Resources;

use App\Models\PaySchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PaySchedule
 */
class PayScheduleResource extends JsonResource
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
            'frequency' => $this->frequency,
            'first_cutoff_end_day' => $this->first_cutoff_end_day,
            'pay_weekday' => $this->pay_weekday,
            'is_active' => $this->is_active,
            'is_default' => $this->is_default,
            'is_used' => $this->isUsed(),
            'has_periods' => $this->hasPeriods(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
