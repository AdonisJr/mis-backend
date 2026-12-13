<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkScheduleDay extends Model
{
    private const TIME_INPUT_FORMAT = '!H:i:s';

    private const SECONDS_PER_MINUTE = 60;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['weekday', 'start_time', 'end_time'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'weekday' => 'integer',
        ];
    }

    /** @return BelongsTo<WorkSchedule, $this> */
    public function workSchedule(): BelongsTo
    {
        return $this->belongsTo(WorkSchedule::class);
    }

    public function countLateMinutes(string $timeIn, int $graceMinutes): int
    {
        $minutesAfterStart = self::countWholeMinutes($this->start_time, $timeIn);

        return $minutesAfterStart <= $graceMinutes ? 0 : $minutesAfterStart;
    }

    public function countUndertimeMinutes(string $timeOut): int
    {
        return self::countWholeMinutes($timeOut, $this->end_time);
    }

    public function countOvertimeMinutes(string $timeOut): int
    {
        return self::countWholeMinutes($this->end_time, $timeOut);
    }

    // whole minutes from the first time to the second; a negative gap counts as 0
    public static function countWholeMinutes(string $fromTime, string $toTime): int
    {
        $from = CarbonImmutable::createFromFormat(self::TIME_INPUT_FORMAT, $fromTime);
        $to = CarbonImmutable::createFromFormat(self::TIME_INPUT_FORMAT, $toTime);

        return max(0, intdiv($to->getTimestamp() - $from->getTimestamp(), self::SECONDS_PER_MINUTE));
    }
}
