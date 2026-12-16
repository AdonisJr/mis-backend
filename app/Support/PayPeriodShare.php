<?php

namespace App\Support;

use App\Models\PayPeriod;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/** How a pay period shares its month: how many periods the month has, and what part of a monthly amount the period takes. */
class PayPeriodShare
{
    private ?int $monthPeriodCount = null;

    public function __construct(private readonly PayPeriod $period) {}

    // a period belongs to the month of its end date
    public function countMonthPeriods(): int
    {
        $monthStart = CarbonImmutable::instance($this->period->end_date)->startOfMonth();

        return $this->monthPeriodCount ??= (new PayPeriodGenerator($this->period->paySchedule))->countPeriodsInMonth($monthStart);
    }

    public function isLastOfMonth(): bool
    {
        return $this->period->cutoff_index >= $this->countMonthPeriods();
    }

    // the last period of the month takes the rounding remainder, so the shares add up to the monthly amount
    public function splitMonthlyAmount(BigDecimal $amount): BigDecimal
    {
        $periodCount = $this->countMonthPeriods();
        $share = $amount->dividedBy($periodCount, AssessmentCalculator::MONEY_SCALE, RoundingMode::HalfUp);

        return $this->isLastOfMonth() ? $amount->minus($share->multipliedBy($periodCount - 1)) : $share;
    }
}
