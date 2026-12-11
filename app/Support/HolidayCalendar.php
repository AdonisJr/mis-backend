<?php

namespace App\Support;

use Carbon\CarbonInterface;

class HolidayCalendar
{
    public function isHoliday(CarbonInterface $date): bool
    {
        // no holiday source exists until MIS-52 adds its holiday table; pay dates skip weekends only
        return false;
    }
}
