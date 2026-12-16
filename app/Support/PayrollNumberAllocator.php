<?php

namespace App\Support;

use App\Models\PayrollRun;
use Illuminate\Support\Facades\DB;

class PayrollNumberAllocator
{
    public const PAYROLL_SERIES = 'payroll_run';

    /** Must run inside the approval transaction, as its last lock. */
    public static function allocateNext(): string
    {
        $now = now();
        DB::table('receipt_counters')->insertOrIgnore(['series' => self::PAYROLL_SERIES, 'last_number' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $counterRow = DB::table('receipt_counters')->where('series', self::PAYROLL_SERIES)->lockForUpdate()->first();
        $nextNumber = $counterRow->last_number + 1;
        DB::table('receipt_counters')->where('series', self::PAYROLL_SERIES)->update(['last_number' => $nextNumber, 'updated_at' => $now]);

        // the increment lives in the caller's transaction: a rollback releases the number, so the series never skips or repeats one
        return sprintf(PayrollRun::NUMBER_FORMAT, $nextNumber);
    }
}
