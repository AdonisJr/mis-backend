<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveRequest;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** HR's year-end carry-over: moves what may carry from each balance of the year into the next year and forfeits the rest. */
class LeaveCarryOverRunner
{
    private int $actorId = 0;

    public function __construct(private readonly int $fromYear) {}

    /** @return array{carried: int, forfeited: int, skipped: int} */
    public function carryOver(User $actor): array
    {
        $this->actorId = $actor->id;
        $counts = ['carried' => 0, 'forfeited' => 0, 'skipped' => 0];
        $oldBalances = LeaveBalance::where('year', $this->fromYear)
            ->whereHas('leaveType', fn ($typeQuery) => $typeQuery->where('is_paid', true)->whereNull('max_days_per_request'))
            ->with('leaveType')
            ->orderBy('id')
            ->get();

        foreach ($oldBalances as $oldBalance) {
            $outcome = DB::transaction(fn () => $this->carryBalance($oldBalance), LeaveRequest::TRANSACTION_ATTEMPTS);
            $counts['carried'] += $outcome['is_carried'] ? 1 : 0;
            $counts['forfeited'] += $outcome['is_forfeited'] ? 1 : 0;
            $counts['skipped'] += $outcome['is_skipped'] ? 1 : 0;
        }

        return $counts;
    }

    /** @return array{is_carried: bool, is_forfeited: bool, is_skipped: bool} */
    private function carryBalance(LeaveBalance $oldBalance): array
    {
        $employee = Employee::lockForUpdate()->findOrFail($oldBalance->employee_id);
        $ledger = new LeaveBalanceLedger($employee, $oldBalance->leaveType);
        $lockedBalance = $ledger->lockBalance($this->fromYear);

        if ($ledger->hasEntryKey($lockedBalance, LeaveBalanceEntry::KEY_CARRY_OUT)) {
            return ['is_carried' => false, 'is_forfeited' => false, 'is_skipped' => false];
        }

        if ($this->hasPendingRequest($lockedBalance)) {
            return ['is_carried' => false, 'is_forfeited' => false, 'is_skipped' => true];
        }

        $available = BigDecimal::max($lockedBalance->findAvailable(), BigDecimal::zero());
        $carriedDays = $this->findCarriedDays($oldBalance, $available);
        $forfeitedDays = $available->minus($carriedDays);

        $ledger->postEntry($lockedBalance, $this->buildEntry([LeaveBalanceEntry::TYPE_CARRY_OUT, LeaveBalanceEntry::KEY_CARRY_OUT], $carriedDays->negated()));
        $ledger->postEntry($lockedBalance, $this->buildEntry([LeaveBalanceEntry::TYPE_EXPIRY, LeaveBalanceEntry::KEY_CARRY_FORFEIT], $forfeitedDays->negated()));
        $this->carryIntoNextYear($ledger, $carriedDays);

        return ['is_carried' => $carriedDays->isPositive(), 'is_forfeited' => $forfeitedDays->isPositive(), 'is_skipped' => false];
    }

    private function findCarriedDays(LeaveBalance $oldBalance, BigDecimal $available): BigDecimal
    {
        $leaveType = $oldBalance->leaveType;

        if (! $leaveType->is_carry_over_allowed || ! $available->isPositive()) {
            return BigDecimal::zero()->toScale(2);
        }

        return $leaveType->carry_over_max_days === null ? $available : BigDecimal::min($available, $leaveType->carry_over_max_days)->toScale(2);
    }

    private function carryIntoNextYear(LeaveBalanceLedger $ledger, BigDecimal $carriedDays): void
    {
        if (! $carriedDays->isPositive()) {
            return;
        }

        $ledger->postEntry($ledger->lockBalance($this->fromYear + 1), $this->buildEntry([LeaveBalanceEntry::TYPE_CARRY_IN, LeaveBalanceEntry::KEY_CARRY_IN], $carriedDays));
    }

    /** @param array{0: string, 1: string} $typeAndKey */
    private function buildEntry(array $typeAndKey, BigDecimal $signedDays): LeaveBalanceEntry
    {
        return new LeaveBalanceEntry([
            'entry_type' => $typeAndKey[0],
            'entry_key' => $typeAndKey[1],
            'amount' => (string) $signedDays->toScale(2),
            'user_id' => $this->actorId,
        ]);
    }

    // JSON is read in PHP only, so the pending requests of the type are filtered by their year keys here
    private function hasPendingRequest(LeaveBalance $balance): bool
    {
        return LeaveRequest::where('employee_id', $balance->employee_id)
            ->where('leave_type_id', $balance->leave_type_id)
            ->where('status', LeaveRequest::STATUS_PENDING)
            ->get(['days_by_year'])
            ->contains(fn (LeaveRequest $pendingRequest) => array_key_exists($this->fromYear, $pendingRequest->days_by_year));
    }
}
