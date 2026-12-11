<?php

namespace App\Support;

use App\Models\Employee;
use Illuminate\Support\Facades\DB;

class EmployeeNumberAllocator
{
    public const SERIES = 'employee';

    /** Must run inside the create transaction. */
    public static function allocateNext(): string
    {
        $now = now();
        DB::table('receipt_counters')->insertOrIgnore(['series' => self::SERIES, 'last_number' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $counterRow = DB::table('receipt_counters')->where('series', self::SERIES)->lockForUpdate()->first();
        $nextNumber = $counterRow->last_number + 1;
        DB::table('receipt_counters')->where('series', self::SERIES)->update(['last_number' => $nextNumber, 'updated_at' => $now]);

        // the increment lives in the caller's transaction: a rollback releases the number, so the series never skips or repeats one
        return sprintf(Employee::NUMBER_FORMAT, $nextNumber);
    }
}
