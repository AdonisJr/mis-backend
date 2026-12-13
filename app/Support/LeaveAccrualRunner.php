<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The daily leave run: credits every accrual due date once, then expires carried days that are past their date. */
class LeaveAccrualRunner
{
    /** @var Collection<int, LeaveType> */
    private Collection $accruingTypes;

    /** @var array<int, list<CarbonImmutable>> the due dates to process, keyed by leave type id */
    private array $dueDatesByType = [];

    public function __construct(private readonly CarbonImmutable $runDate)
    {
        $this->accruingTypes = collect();
    }

    /** @return array{accrued: int, expired: int} */
    public function run(): array
    {
        $this->loadDueDates();
        $accruedCount = 0;

        if ($this->dueDatesByType !== []) {
            $accruedCount = $this->accrueAllEmployees();
            $this->markProcessed();
        }

        return ['accrued' => $accruedCount, 'expired' => $this->expireAllCarriedDays()];
    }

    private function loadDueDates(): void
    {
        $this->accruingTypes = LeaveType::where('is_active', true)
            ->where('is_paid', true)
            ->whereNull('max_days_per_request')
            ->where('requires_confirmation', false)
            ->whereIn('accrual_method', [LeaveType::ACCRUAL_YEARLY, LeaveType::ACCRUAL_MONTHLY])
            ->get();

        foreach ($this->accruingTypes as $accruingType) {
            $dueDates = $accruingType->listDueDates($this->runDate);

            if ($dueDates !== []) {
                $this->dueDatesByType[$accruingType->id] = $dueDates;
            }
        }
    }

    private function accrueAllEmployees(): int
    {
        $accruedCount = 0;

        foreach (Employee::orderBy('id')->pluck('id') as $employeeId) {
            $accruedCount += DB::transaction(fn () => $this->accrueEmployee($employeeId), LeaveRequest::TRANSACTION_ATTEMPTS);
        }

        return $accruedCount;
    }

    // the processed due dates are final even when an employee got nothing from them, so they are never retried
    private function markProcessed(): void
    {
        foreach ($this->accruingTypes as $accruingType) {
            $dueDates = $this->dueDatesByType[$accruingType->id] ?? [];

            if ($dueDates !== []) {
                $accruingType->forceFill(['accrued_through' => end($dueDates)->toDateString()])->save();
            }
        }
    }

    private function accrueEmployee(int $employeeId): int
    {
        $employee = Employee::lockForUpdate()->findOrFail($employeeId);
        $accruedCount = 0;

        foreach ($this->accruingTypes as $accruingType) {
            $accruedCount += $this->accrueType(new LeaveBalanceLedger($employee, $accruingType));
        }

        return $accruedCount;
    }

    private function accrueType(LeaveBalanceLedger $ledger): int
    {
        $accruedCount = 0;

        foreach ($this->dueDatesByType[$ledger->leaveType->id] ?? [] as $dueDate) {
            $accruedCount += $this->creditDueDate($ledger, $dueDate);
        }

        return $accruedCount;
    }

    private function creditDueDate(LeaveBalanceLedger $ledger, CarbonImmutable $dueDate): int
    {
        $credit = $ledger->leaveType->findDueCredit($ledger->employee, $dueDate);
        $credit = $credit === null ? null : $this->applyCap($ledger, $credit, $dueDate->year);

        if ($credit === null || ! $credit->isGreaterThan(BigDecimal::zero())) {
            return 0;
        }

        $balance = $ledger->lockBalance($dueDate->year);
        $entryKey = $ledger->leaveType->buildAccrualKey($dueDate);

        if ($ledger->hasEntryKey($balance, $entryKey)) {
            return 0;
        }

        $ledger->postEntry($balance, new LeaveBalanceEntry([
            'entry_type' => LeaveBalanceEntry::TYPE_ACCRUAL,
            'entry_key' => $entryKey,
            'amount' => (string) $credit->toScale(2),
        ]));

        return 1;
    }

    private function applyCap(LeaveBalanceLedger $ledger, BigDecimal $credit, int $year): BigDecimal
    {
        $capDays = $ledger->leaveType->accrual_cap_days;

        if ($capDays === null) {
            return $credit;
        }

        $accruedSoFar = LeaveBalance::where('employee_id', $ledger->employee->id)
            ->where('leave_type_id', $ledger->leaveType->id)
            ->where('year', $year)
            ->value('accrued') ?? '0';

        return BigDecimal::min($credit, BigDecimal::of($capDays)->minus($accruedSoFar));
    }

    private function expireAllCarriedDays(): int
    {
        $expiringBalances = LeaveBalance::whereHas('leaveType', fn ($typeQuery) => $typeQuery
            ->where('is_paid', true)
            ->whereNull('max_days_per_request')
            ->where('is_carry_over_allowed', true)
            ->whereNotNull('carry_over_expiry_months'))
            ->where('carried_in', '>', 0)
            ->whereDoesntHave('entries', fn ($entryQuery) => $entryQuery->where('entry_key', LeaveBalanceEntry::KEY_CARRY_EXPIRY))
            ->with('leaveType')
            ->orderBy('id')
            ->get();
        $expiredCount = 0;

        foreach ($expiringBalances as $expiringBalance) {
            $expiryDate = $expiringBalance->leaveType->findCarriedExpiryDate($expiringBalance->year);
            $isDue = $expiryDate !== null && $expiryDate->lessThanOrEqualTo($this->runDate);
            $expiredCount += $isDue ? DB::transaction(fn () => $this->expireCarriedDays($expiringBalance), LeaveRequest::TRANSACTION_ATTEMPTS) : 0;
        }

        return $expiredCount;
    }

    // used days consume carried days first, so only the unused rest of the carried days expires; the marker is written even at zero
    private function expireCarriedDays(LeaveBalance $balance): int
    {
        $employee = Employee::lockForUpdate()->findOrFail($balance->employee_id);
        $ledger = new LeaveBalanceLedger($employee, $balance->leaveType);
        $lockedBalance = $ledger->lockBalance($balance->year);

        if ($ledger->hasEntryKey($lockedBalance, LeaveBalanceEntry::KEY_CARRY_EXPIRY)) {
            return 0;
        }

        $unusedCarried = BigDecimal::max(BigDecimal::of($lockedBalance->carried_in)->minus($lockedBalance->used), BigDecimal::zero());
        $expiredDays = BigDecimal::min($unusedCarried, BigDecimal::max($lockedBalance->findAvailable(), BigDecimal::zero()));
        $ledger->postEntry($lockedBalance, new LeaveBalanceEntry([
            'entry_type' => LeaveBalanceEntry::TYPE_EXPIRY,
            'entry_key' => LeaveBalanceEntry::KEY_CARRY_EXPIRY,
            'amount' => (string) $expiredDays->negated()->toScale(2),
        ]));

        return $expiredDays->isGreaterThan(BigDecimal::zero()) ? 1 : 0;
    }
}
