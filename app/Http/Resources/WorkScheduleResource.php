<?php

namespace App\Http\Resources;

use App\Models\WorkSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WorkSchedule
 */
class WorkScheduleResource extends JsonResource
{
    private const TIME_LENGTH = 5;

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
            'break_minutes' => $this->break_minutes,
            'grace_minutes' => $this->grace_minutes,
            'days' => $this->days->map(fn ($day) => [
                'weekday' => $day->weekday,
                'start_time' => substr($day->start_time, 0, self::TIME_LENGTH),
                'end_time' => substr($day->end_time, 0, self::TIME_LENGTH),
            ])->all(),
            'rest_days' => $this->listRestDays(),
            'is_active' => $this->is_active,
            'is_default' => $this->is_default,
            'is_used' => $this->isUsed(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
