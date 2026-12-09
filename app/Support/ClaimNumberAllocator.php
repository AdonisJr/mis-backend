<?php

namespace App\Support;

use App\Models\GovernmentClaim;
use Illuminate\Support\Facades\DB;

class ClaimNumberAllocator
{
    public const GC_SERIES = 'government_claim';

    /** Must run inside the claim transaction. */
    public static function allocateNext(): string
    {
        $now = now();
        DB::table('receipt_counters')->insertOrIgnore(['series' => self::GC_SERIES, 'last_number' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $counterRow = DB::table('receipt_counters')->where('series', self::GC_SERIES)->lockForUpdate()->first();
        $nextNumber = $counterRow->last_number + 1;
        DB::table('receipt_counters')->where('series', self::GC_SERIES)->update(['last_number' => $nextNumber, 'updated_at' => $now]);

        // the increment lives in the caller's transaction: a rollback releases the number, so the series never skips or repeats one
        return sprintf(GovernmentClaim::NUMBER_FORMAT, $nextNumber);
    }
}
