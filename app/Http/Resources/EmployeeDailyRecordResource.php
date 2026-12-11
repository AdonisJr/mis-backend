<?php

namespace App\Http\Resources;

use App\Models\EmployeeDailyRecord;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployeeDailyRecord
 */
class EmployeeDailyRecordResource extends JsonResource
{
    private const TIME_LENGTH = 5;

    private bool $isLocked = false;

    public function markLocked(bool $isLocked): static
    {
        $this->isLocked = $isLocked;

        return $this;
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
            'date' => $this->date,
            'status' => $this->status,
            'first_in' => $this->first_in,
            'last_out' => $this->last_out,
            'scheduled_start' => $this->scheduled_start === null ? null : substr($this->scheduled_start, 0, self::TIME_LENGTH),
            'scheduled_end' => $this->scheduled_end === null ? null : substr($this->scheduled_end, 0, self::TIME_LENGTH),
            'late_minutes' => $this->late_minutes,
            'undertime_minutes' => $this->undertime_minutes,
            'overtime_minutes' => $this->overtime_minutes,
            'is_missing_out' => $this->is_missing_out,
            'is_early_in' => $this->is_early_in,
            'is_cross_midnight' => $this->is_cross_midnight,
            'is_corrected' => $this->is_corrected,
            'is_locked' => $this->isLocked,
        ];
    }
}
