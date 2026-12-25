<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployeeDailyRecord;
use App\Models\EmployeeRateChange;
use App\Models\EmployeeWorkSchedule;
use App\Models\Holiday;
use App\Models\LeaveBalance;
use App\Models\PayrollCarriedDay;
use App\Models\PayrollDeferral;
use App\Models\PayrollRunAdjustment;
use App\Models\PayrollRunLine;
use App\Models\PaySchedule;
use App\Models\PreviousEmployerIncome;
use App\Models\WorkScheduleDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Everything one employee's line is computed from, loaded in bulk by PayrollInputLoader; it runs no query. */
class PayrollEmployeeInputs
{
    /** @var array<string, PayrollDay>|null */
    private ?array $periodDays = null;

    /** @var array<int, PayrollRate> */
    private array $rateByRateChangeId = [];

    private bool $isLateRateUsed = false;

    /**
     * @param  Collection<int, EmployeeRateChange>  $rateChanges  oldest first
     * @param  Collection<int, EmployeeWorkSchedule>  $workAssignments  oldest first, with the schedule and its days
     * @param  array<string, string>  $holidayTypes  Y-m-d => pay holiday type
     * @param  Collection<string, EmployeeDailyRecord>  $records  the stored records from the period start to the cut-off
     * @param  array<string, true>  $coveredDates  dates another approved regular line already paid
     * @param  Collection<int, PayrollCarriedDay>  $carriedDays  open carried days up to the run's data date
     * @param  Collection<string, EmployeeDailyRecord>  $carriedRecords
     * @param  Collection<int, PayrollDeferral>  $deferrals  open deferrals, oldest first
     * @param  Collection<int, PayrollRunLine>  $monthLines  the employee's approved lines of the run's month, with items
     * @param  Collection<int, PayrollRunAdjustment>  $adjustments
     * @param  list<array<string, mixed>>  $recurringItems  PayrollInputFinder::findRecurringItems()
     * @param  list<array<string, mixed>>  $loanAmortizations  PayrollInputFinder::findLoanAmortizations(), or a final pay run's loan clearances
     * @param  Collection<int, PayrollRunLine>  $yearLines  the employee's locked lines paid in the run's year, with items; empty for a run with no purpose
     * @param  Collection<int, LeaveBalance>  $convertibleBalances  the final pay run's cash-convertible balances that still have days
     * @param  list<array<string, mixed>>  $benefitPremiums  PayrollInputFinder::findBenefitPremiums() with the pay item type; empty for an off-cycle run
     */
    public function __construct(
        public readonly Employee $employee,
        public readonly Collection $rateChanges,
        public readonly Collection $workAssignments,
        public readonly ?PaySchedule $paySchedule,
        public readonly array $holidayTypes,
        public readonly Collection $records,
        public readonly bool $hasTimeLogs,
        public readonly array $coveredDates,
        public readonly Collection $carriedDays,
        public readonly Collection $carriedRecords,
        public readonly bool $hasCarriedTimeLogs,
        public readonly Collection $deferrals,
        public readonly Collection $monthLines,
        public readonly Collection $adjustments,
        public readonly array $recurringItems,
        public readonly array $loanAmortizations,
        public readonly Collection $yearLines,
        public readonly ?PreviousEmployerIncome $previousIncome,
        public readonly Collection $convertibleBalances,
        public readonly array $benefitPremiums,
    ) {}

    // the rate in force on the separation date, the one a leave conversion pays at
    public function findSeparationRate(): ?PayrollRate
    {
        $separationDate = $this->employee->separation_date?->toDateString();
        $rateChange = $separationDate === null ? null : $this->rateChanges->last(fn (EmployeeRateChange $change) => $change->effective_date->toDateString() <= $separationDate);

        return $rateChange === null ? null : new PayrollRate($rateChange->pay_basis, (string) $rateChange->rate);
    }

    public function hasNoCard(): bool
    {
        return $this->employee->rfid === null;
    }

    public function hasLateRate(): bool
    {
        return $this->isLateRateUsed;
    }

    /** @return array<string, PayrollDay> the dates of the period, keyed by Y-m-d */
    public function listPeriodDays(PayrollRunContext $context): array
    {
        if ($this->periodDays !== null) {
            return $this->periodDays;
        }

        $period = $context->period;
        $periodEnd = CarbonImmutable::instance($period->end_date);
        $this->periodDays = [];

        for ($date = CarbonImmutable::instance($period->start_date); $date->lessThanOrEqualTo($periodEnd); $date = $date->addDay()) {
            $this->periodDays[$date->toDateString()] = $this->buildPeriodDay($date, $context);
        }

        return $this->periodDays;
    }

    /** @return list<array{carried: PayrollCarriedDay, day: PayrollDay}> the open carried dates that have a stored record, oldest first */
    public function listCarriedDays(): array
    {
        $isWaived = $this->hasNoCard() && ! $this->hasCarriedTimeLogs;
        $carriedList = [];

        foreach ($this->carriedDays->sortBy(fn (PayrollCarriedDay $carried) => $carried->date->toDateString()) as $carried) {
            $dateKey = $carried->date->toDateString();
            $record = $this->carriedRecords->get($dateKey);

            if ($record === null) {
                continue;
            }

            $rate = PayrollRate::freeze($carried);
            $holidayType = $this->findRecordedHolidayType($dateKey, $record);
            $minutes = $this->countRecordedScheduledMinutes($dateKey, $record);
            $carriedList[] = ['carried' => $carried, 'day' => new PayrollDay(CarbonImmutable::parse($dateKey), true, $minutes, $holidayType, $record, false, $rate, $isWaived)];
        }

        return $carriedList;
    }

    private function buildPeriodDay(CarbonImmutable $date, PayrollRunContext $context): PayrollDay
    {
        $dateKey = $date->toDateString();
        $isAfterCutoff = $context->asOf === null || $date->greaterThan($context->asOf);
        $record = $isAfterCutoff ? null : $this->records->get($dateKey);
        $isPayable = $this->employee->isEmployedOn($date) && ! isset($this->coveredDates[$dateKey]);
        $holidayType = $record === null ? ($this->holidayTypes[$dateKey] ?? null) : $this->findRecordedHolidayType($dateKey, $record);
        $minutes = $record === null ? $this->countPlannedScheduledMinutes($date) : $this->countRecordedScheduledMinutes($dateKey, $record);
        $rate = $this->findRateOn($date, CarbonImmutable::instance($context->period->end_date));
        $isWaived = $this->hasNoCard() && ! $this->hasTimeLogs;

        if ($isPayable && $rate !== null && $this->isRateBeforeFirstChange($date)) {
            $this->isLateRateUsed = true;
        }

        return new PayrollDay($date, $isPayable, $minutes, $holidayType, $record, $record === null, $rate, $isWaived);
    }

    // the rate in force on the date; a date before the first change takes the first change when it is effective by the period end
    private function findRateOn(CarbonImmutable $date, CarbonImmutable $periodEnd): ?PayrollRate
    {
        $rateChange = $this->rateChanges->last(fn (EmployeeRateChange $change) => $change->effective_date->toDateString() <= $date->toDateString());
        $rateChange ??= $this->rateChanges->first(fn (EmployeeRateChange $change) => $change->effective_date->toDateString() <= $periodEnd->toDateString());

        if ($rateChange === null) {
            return null;
        }

        return $this->rateByRateChangeId[$rateChange->id] ??= new PayrollRate($rateChange->pay_basis, (string) $rateChange->rate);
    }

    private function isRateBeforeFirstChange(CarbonImmutable $date): bool
    {
        $firstChange = $this->rateChanges->first();

        return $firstChange !== null && $firstChange->effective_date->toDateString() > $date->toDateString();
    }

    private function findRecordedHolidayType(string $dateKey, EmployeeDailyRecord $record): ?string
    {
        if ($record->status !== EmployeeDailyRecord::STATUS_HOLIDAY) {
            return null;
        }

        return $this->holidayTypes[$dateKey] ?? Holiday::TYPE_REGULAR;
    }

    // the schedule in force on the date, else the first one the employee has
    private function findAssignmentOn(string $dateKey): ?EmployeeWorkSchedule
    {
        $assignment = $this->workAssignments->last(fn (EmployeeWorkSchedule $candidate) => $candidate->effective_from->toDateString() <= $dateKey);

        return $assignment ?? $this->workAssignments->first();
    }

    private function countPlannedScheduledMinutes(CarbonImmutable $date): int
    {
        $assignment = $this->findAssignmentOn($date->toDateString());
        $scheduleDay = $assignment?->workSchedule->findDayFor($date);

        if ($scheduleDay === null) {
            return 0;
        }

        return $this->subtractBreak($assignment, WorkScheduleDay::countWholeMinutes($scheduleDay->start_time, $scheduleDay->end_time));
    }

    private function countRecordedScheduledMinutes(string $dateKey, EmployeeDailyRecord $record): int
    {
        $assignment = $this->findAssignmentOn($dateKey);

        if ($assignment === null || $record->scheduled_start === null || $record->scheduled_end === null) {
            return 0;
        }

        return $this->subtractBreak($assignment, WorkScheduleDay::countWholeMinutes($record->scheduled_start, $record->scheduled_end));
    }

    private function subtractBreak(EmployeeWorkSchedule $assignment, int $spanMinutes): int
    {
        return max(0, $spanMinutes - $assignment->workSchedule->break_minutes);
    }
}
