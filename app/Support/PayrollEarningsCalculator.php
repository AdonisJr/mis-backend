<?php

namespace App\Support;

use App\Models\EmployeeDailyRecord;
use App\Models\PayItemType;
use App\Models\PayrollRunItem;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Basic pay, absences and tardiness of the days up to the cut-off, plus the line's timekeeping figures. */
class PayrollEarningsCalculator
{
    private const MINUTES_PER_HOUR = 60;

    private const WORK_SCALE = 10;

    /** @var array<string, PayrollDay> every date of the period */
    private array $periodDays = [];

    /** @var array<string, PayrollDay> the payable dates that have a rate */
    private array $payableDays = [];

    public function __construct(private readonly PayrollEmployeeInputs $inputs, private readonly PayrollRunContext $context) {}

    public function apply(PayrollLineDraft $draft): void
    {
        $this->periodDays = $this->inputs->listPeriodDays($this->context);
        $payableDays = $this->payableDays = array_filter($this->periodDays, fn (PayrollDay $day) => $day->isPayable && $day->rate !== null);

        $this->recordTimekeeping($draft, $payableDays);
        $this->recordCarriedRows($draft, $payableDays);
        $this->recordFrozenRate($draft, $payableDays);
        $basicTotal = $this->addBasicItems($draft);
        $absences = $this->addAbsences($draft, $basicTotal);
        $this->addTardiness($draft, $basicTotal->minus($absences));
    }

    /** @param array<string, PayrollDay> $payableDays */
    private function recordTimekeeping(PayrollLineDraft $draft, array $payableDays): void
    {
        $absentDays = BigDecimal::zero();
        $leaveDays = BigDecimal::zero();

        foreach ($payableDays as $day) {
            $this->countDay($draft, $day);
            $absentDays = $absentDays->plus($day->countAbsentShare());
            $leaveDays = $leaveDays->plus($this->countLeaveShare($day));
        }

        $draft->setAttribute('days_absent', (string) $absentDays->toScale(1));
        $draft->setAttribute('paid_leave_days', (string) $leaveDays->toScale(1));
        $this->addWarnings($draft);
    }

    private function countDay(PayrollLineDraft $draft, PayrollDay $day): void
    {
        if ($day->isAssumed) {
            $draft->addToCount('assumed_days', $day->isScheduled() ? 1 : 0);

            return;
        }

        $record = $day->record;
        $draft->addToCount('scheduled_days', $day->isScheduled() ? 1 : 0);
        $draft->addToCount('days_worked', $record->status === EmployeeDailyRecord::STATUS_PRESENT ? 1 : 0);
        $draft->addToCount('holidays', $record->status === EmployeeDailyRecord::STATUS_HOLIDAY ? 1 : 0);
        $draft->addToCount('missing_out_days', $record->is_missing_out ? 1 : 0);
        $draft->addToCount('late_minutes', $record->late_minutes);
        $draft->addToCount('undertime_minutes', $record->undertime_minutes);
        $draft->addToCount('overtime_minutes', $record->overtime_minutes);
    }

    private function countLeaveShare(PayrollDay $day): BigDecimal
    {
        if ($day->isAssumed || $day->record === null) {
            return BigDecimal::zero();
        }

        if ($day->record->status === EmployeeDailyRecord::STATUS_ON_LEAVE) {
            return BigDecimal::one();
        }

        return $day->record->is_half_day_leave ? BigDecimal::of('0.5') : BigDecimal::zero();
    }

    private function addWarnings(PayrollLineDraft $draft): void
    {
        $hasNoRecords = $this->context->asOf !== null && $this->inputs->hasNoCard() && ! $this->inputs->hasTimeLogs;

        foreach ([
            'missing_time_out' => $draft->getAttribute('missing_out_days') > 0,
            'no_time_records' => $hasNoRecords,
            'days_assumed' => $draft->getAttribute('assumed_days') > 0,
            'rate_starts_late' => $this->inputs->hasLateRate(),
        ] as $warning => $isRaised) {
            if ($isRaised) {
                $draft->addWarning($warning);
            }
        }
    }

    // every payable date after the cut-off is paid as scheduled now and corrected by a later run; rest days are carried too, for their premiums
    /** @param array<string, PayrollDay> $payableDays */
    private function recordCarriedRows(PayrollLineDraft $draft, array $payableDays): void
    {
        foreach ($payableDays as $dateKey => $day) {
            if ($this->context->asOf !== null && ! $day->date->greaterThan($this->context->asOf)) {
                continue;
            }

            $draft->addCarriedRow([
                'date' => $dateKey,
                'pay_basis' => $day->rate->getBasis(),
                'daily_rate' => (string) $day->rate->getDailyRate(),
                'hourly_rate' => (string) $day->rate->getHourlyRate(),
                'assumed_amount' => $this->calculateAssumedAmount($day),
            ]);
        }
    }

    // monthly pay is a period amount, so a day assumes none of it
    private function calculateAssumedAmount(PayrollDay $day): string
    {
        $basis = $day->rate->getBasis();

        if ($basis === PayrollRate::BASIS_MONTHLY) {
            return '0.00';
        }

        $unitPay = $basis === PayrollRate::BASIS_DAILY ? $day->rate->getDailyRate() : $day->rate->getHourlyRate()->multipliedBy($day->countHours());

        return AssessmentCalculator::formatMoney($unitPay->multipliedBy($day->countPaidShare()));
    }

    // the rate on the last payable date is the one the line freezes
    /** @param array<string, PayrollDay> $payableDays */
    private function recordFrozenRate(PayrollLineDraft $draft, array $payableDays): void
    {
        $lastDay = $payableDays === [] ? null : end($payableDays);

        if ($lastDay === null) {
            return;
        }

        $draft->setAttribute('pay_basis', $lastDay->rate->getBasis());
        $draft->setAttribute('rate', (string) BigDecimal::of($lastDay->rate->getRate())->toScale(AssessmentCalculator::MONEY_SCALE));
        $draft->setAttribute('daily_rate', (string) $lastDay->rate->getDailyRate());
        $draft->setAttribute('hourly_rate', (string) $lastDay->rate->getHourlyRate());
    }

    private function addBasicItems(PayrollLineDraft $draft): BigDecimal
    {
        $stretches = [];

        foreach ($this->payableDays as $day) {
            $stretches[$day->rate->getKey()][] = $day;
        }

        $scheduledDayCount = count(array_filter($this->periodDays, fn (PayrollDay $day) => $day->isScheduled()));
        $basicType = $this->context->findType(PayItemType::CODE_BASIC);
        $basicTotal = BigDecimal::zero();

        foreach ($stretches as $stretchDays) {
            $basicItem = $this->buildBasicItem($stretchDays, $scheduledDayCount);
            $basicTotal = $basicTotal->plus($basicItem['amount']);
            $draft->addItem([...PayrollRunContext::describeItemType($basicType), 'kind' => PayrollRunItem::KIND_EARNING, 'source' => PayrollRunItem::SOURCE_COMPUTED, ...$basicItem]);
        }

        return $basicTotal;
    }

    /**
     * @param  list<PayrollDay>  $stretchDays  the payable dates of one rate
     * @return array{amount: string, quantity: string, unit: string, rate: string}
     */
    private function buildBasicItem(array $stretchDays, int $scheduledDayCount): array
    {
        $rate = $stretchDays[0]->rate;

        return match ($rate->getBasis()) {
            PayrollRate::BASIS_MONTHLY => $this->buildMonthlyBasic($stretchDays, $scheduledDayCount),
            PayrollRate::BASIS_DAILY => $this->buildPaidBasic($stretchDays, ['count' => fn (PayrollDay $day) => BigDecimal::one(), 'rate' => $rate->getDailyRate(), 'unit' => PayrollRunItem::UNIT_DAY]),
            default => $this->buildPaidBasic($stretchDays, ['count' => fn (PayrollDay $day) => $day->countHours(), 'rate' => $rate->getHourlyRate(), 'unit' => PayrollRunItem::UNIT_HOUR]),
        };
    }

    /**
     * @param  list<PayrollDay>  $stretchDays
     * @return array{amount: string, quantity: string, unit: string, rate: string}
     */
    private function buildMonthlyBasic(array $stretchDays, int $scheduledDayCount): array
    {
        $payableScheduledDays = count(array_filter($stretchDays, fn (PayrollDay $day) => $day->isScheduled()));
        $periodPay = $this->context->share->splitMonthlyAmount(BigDecimal::of($stretchDays[0]->rate->getRate()));

        if ($scheduledDayCount === 0) {
            return ['amount' => '0.00', 'quantity' => '0.00', 'unit' => PayrollRunItem::UNIT_DAY, 'rate' => '0.0000'];
        }

        $dayPay = $periodPay->dividedBy($scheduledDayCount, self::WORK_SCALE, RoundingMode::HalfUp);

        return [
            'amount' => AssessmentCalculator::formatMoney($dayPay->multipliedBy($payableScheduledDays)),
            'quantity' => (string) BigDecimal::of($payableScheduledDays)->toScale(2),
            'unit' => PayrollRunItem::UNIT_DAY,
            'rate' => (string) $dayPay->toScale(PayrollRate::RATE_SCALE, RoundingMode::HalfUp),
        ];
    }

    /**
     * @param  list<PayrollDay>  $stretchDays
     * @param  array{count: callable(PayrollDay): BigDecimal, rate: BigDecimal, unit: string}  $basis  how one paid share becomes units, the unit rate and the unit name
     * @return array{amount: string, quantity: string, unit: string, rate: string}
     */
    private function buildPaidBasic(array $stretchDays, array $basis): array
    {
        ['count' => $countUnits, 'rate' => $unitRate, 'unit' => $unit] = $basis;
        $units = array_reduce($stretchDays, fn (BigDecimal $total, PayrollDay $day) => $total->plus($day->countPaidShare()->multipliedBy($countUnits($day))), BigDecimal::zero());

        return [
            'amount' => AssessmentCalculator::formatMoney($unitRate->multipliedBy($units)),
            'quantity' => (string) $units->toScale(2, RoundingMode::HalfUp),
            'unit' => $unit,
            'rate' => (string) $unitRate->toScale(PayrollRate::RATE_SCALE),
        ];
    }

    // only monthly staff have an absences item; daily and hourly staff are simply not paid for the day
    private function addAbsences(PayrollLineDraft $draft, BigDecimal $basicTotal): BigDecimal
    {
        $absentDays = BigDecimal::zero();
        $absenceAmount = BigDecimal::zero();

        foreach ($this->payableDays as $day) {
            $share = $day->countAbsentShare();
            $isMonthly = $day->rate->getBasis() === PayrollRate::BASIS_MONTHLY;
            $absentDays = $isMonthly ? $absentDays->plus($share) : $absentDays;
            $absenceAmount = $isMonthly ? $absenceAmount->plus($day->rate->getDailyRate()->multipliedBy($share)) : $absenceAmount;
        }

        $cappedAmount = BigDecimal::min($absenceAmount->toScale(AssessmentCalculator::MONEY_SCALE, RoundingMode::HalfUp), $basicTotal);

        if ($cappedAmount->isZero()) {
            return BigDecimal::zero();
        }

        $lastRate = end($this->payableDays)->rate;
        $draft->addItem([
            ...PayrollRunContext::describeItemType($this->context->findType(PayItemType::CODE_ABSENCES)),
            'kind' => PayrollRunItem::KIND_ATTENDANCE,
            'source' => PayrollRunItem::SOURCE_COMPUTED,
            'quantity' => (string) $absentDays->toScale(2),
            'unit' => PayrollRunItem::UNIT_DAY,
            'rate' => (string) $lastRate->getDailyRate(),
            'amount' => AssessmentCalculator::formatMoney($cappedAmount),
        ]);

        return $cappedAmount;
    }

    private function addTardiness(PayrollLineDraft $draft, BigDecimal $room): void
    {
        $tardyMinutes = 0;
        $tardyAmount = BigDecimal::zero();

        foreach ($this->payableDays as $day) {
            $minutes = $day->countTardyMinutes();
            $tardyMinutes += $minutes;
            $tardyAmount = $tardyAmount->plus($day->rate->getHourlyRate()->multipliedBy($minutes)->dividedBy(self::MINUTES_PER_HOUR, self::WORK_SCALE, RoundingMode::HalfUp));
        }

        $cappedAmount = BigDecimal::min($tardyAmount->toScale(AssessmentCalculator::MONEY_SCALE, RoundingMode::HalfUp), $room);

        if ($cappedAmount->isLessThanOrEqualTo(0)) {
            return;
        }

        $draft->addItem([
            ...PayrollRunContext::describeItemType($this->context->findType(PayItemType::CODE_TARDINESS)),
            'kind' => PayrollRunItem::KIND_ATTENDANCE,
            'source' => PayrollRunItem::SOURCE_COMPUTED,
            'quantity' => (string) BigDecimal::of($tardyMinutes)->toScale(2),
            'unit' => PayrollRunItem::UNIT_MINUTE,
            'rate' => (string) end($this->payableDays)->rate->getHourlyRate()->dividedBy(self::MINUTES_PER_HOUR, PayrollRate::RATE_SCALE, RoundingMode::HalfUp),
            'amount' => AssessmentCalculator::formatMoney($cappedAmount),
        ]);
    }
}
