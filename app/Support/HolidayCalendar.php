<?php

namespace App\Support;

use App\Models\Holiday;
use Carbon\CarbonInterface;

class HolidayCalendar
{
    public function isHoliday(CarbonInterface $date): bool
    {
        return Holiday::whereDate('date', $date->toDateString())->whereIn('type', Holiday::PAY_HOLIDAY_TYPES)->exists();
    }
}
