<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveType;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** Writes the append-only ledger of one employee and leave type; every call must run inside the caller's transaction. */
class LeaveBalanceLedger
{
    private const ZERO = '0.00';

    public function __construct(public readonly Employee $employee, public readonly LeaveType $leaveType) {}

    // the zero row is inserted first so there is always a row to lock, even for the first entry of a year
    public function lockBalance(int $year): LeaveBalance
    {
        $now = now();
        $zeroTotals = array_fill_keys(LeaveBalance::TOTAL_COLUMNS, self::ZERO);

        DB::table('leave_balances')->insertOrIgnore([
            'employee_id' => $this->employee->id,
            'leave_type_id' => $this->leaveType->id,
            'year' => $year,
            ...$zeroTotals,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return LeaveBalance::where('employee_id', $this->employee->id)
            ->where('leave_type_id', $this->leaveType->id)
            ->where('year', $year)
            ->lockForUpdate()
            ->firstOrFail();
    }

    // the entry saves first, so a duplicate entry key throws before any total moves
    public function postEntry(LeaveBalance $balance, LeaveBalanceEntry $entry): LeaveBalanceEntry
    {
        $balance->entries()->save($entry);
        $totalColumn = LeaveBalanceEntry::TOTAL_COLUMN_BY_TYPE[$entry->entry_type];
        $amount = BigDecimal::of($entry->amount);
        $change = in_array($totalColumn, LeaveBalanceEntry::SUBTRACTING_COLUMNS, true) ? $amount->negated() : $amount;
        $balance->forceFill([$totalColumn => (string) BigDecimal::of($balance->{$totalColumn})->plus($change)->toScale(2)])->save();

        return $entry;
    }

    public function hasEntryKey(LeaveBalance $balance, string $entryKey): bool
    {
        return $balance->entries()->where('entry_key', $entryKey)->exists();
    }
}
