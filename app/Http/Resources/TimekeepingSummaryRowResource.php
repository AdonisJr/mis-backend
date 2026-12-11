<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Wraps one row of TimekeepingSummaryBuilder::build().
 */
class TimekeepingSummaryRowResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'employee' => TimekeepingEmployeeResource::make($this->resource['employee']),
            'days_worked' => $this->resource['days_worked'],
            'absences' => $this->resource['absences'],
            'rest_days' => $this->resource['rest_days'],
            'holidays' => $this->resource['holidays'],
            'on_leave_days' => $this->resource['on_leave_days'],
            'late_minutes' => $this->resource['late_minutes'],
            'undertime_minutes' => $this->resource['undertime_minutes'],
            'overtime_minutes' => $this->resource['overtime_minutes'],
            'missing_out_days' => $this->resource['missing_out_days'],
            'is_locked' => $this->resource['is_locked'],
        ];
    }
}
