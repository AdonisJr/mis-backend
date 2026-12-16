<?php

namespace App\Support;

use App\Models\PayrollCarriedDay;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** A pay rate and the daily and hourly rates it gives, each rounded half-up to 4 decimals and frozen on the line. */
class PayrollRate
{
    public const RATE_SCALE = 4;

    private const MONTHS_PER_YEAR = 12;

    public const BASIS_MONTHLY = 'monthly';

    public const BASIS_DAILY = 'daily';

    public const BASIS_HOURLY = 'hourly';

    private readonly BigDecimal $dailyRate;

    private readonly BigDecimal $hourlyRate;

    /** a frozen daily and hourly rate (a carried day) replaces the derived ones */
    public function __construct(
        private readonly string $basis,
        private readonly string $rate,
        ?string $frozenDailyRate = null,
        ?string $frozenHourlyRate = null,
    ) {
        $hoursPerDay = BigDecimal::of(config('payroll.hours_per_day'));
        $exactDaily = $this->deriveExactDailyRate($hoursPerDay);
        $exactHourly = $this->basis === self::BASIS_HOURLY ? BigDecimal::of($rate) : $exactDaily->dividedBy($hoursPerDay, 12, RoundingMode::HalfUp);

        $this->dailyRate = $frozenDailyRate !== null ? BigDecimal::of($frozenDailyRate) : $exactDaily->toScale(self::RATE_SCALE, RoundingMode::HalfUp);
        $this->hourlyRate = $frozenHourlyRate !== null ? BigDecimal::of($frozenHourlyRate) : $exactHourly->toScale(self::RATE_SCALE, RoundingMode::HalfUp);
    }

    // the rates a carried day froze when an approved run paid it as scheduled
    public static function freeze(PayrollCarriedDay $carried): self
    {
        return new self(basis: $carried->pay_basis, rate: (string) $carried->daily_rate, frozenDailyRate: (string) $carried->daily_rate, frozenHourlyRate: (string) $carried->hourly_rate);
    }

    public function getBasis(): string
    {
        return $this->basis;
    }

    public function getRate(): string
    {
        return $this->rate;
    }

    public function getKey(): string
    {
        return $this->basis.'|'.$this->rate;
    }

    public function getDailyRate(): BigDecimal
    {
        return $this->dailyRate;
    }

    public function getHourlyRate(): BigDecimal
    {
        return $this->hourlyRate;
    }

    public function calculateMonthlyEquivalent(): BigDecimal
    {
        $factor = BigDecimal::of(config('payroll.factor'));
        $monthlyEquivalent = match ($this->basis) {
            self::BASIS_MONTHLY => BigDecimal::of($this->rate),
            self::BASIS_DAILY => BigDecimal::of($this->rate)->multipliedBy($factor)->dividedBy(self::MONTHS_PER_YEAR, 12, RoundingMode::HalfUp),
            default => BigDecimal::of($this->rate)->multipliedBy(config('payroll.hours_per_day'))->multipliedBy($factor)->dividedBy(self::MONTHS_PER_YEAR, 12, RoundingMode::HalfUp),
        };

        return $monthlyEquivalent->toScale(AssessmentCalculator::MONEY_SCALE, RoundingMode::HalfUp);
    }

    private function deriveExactDailyRate(BigDecimal $hoursPerDay): BigDecimal
    {
        return match ($this->basis) {
            self::BASIS_MONTHLY => BigDecimal::of($this->rate)->multipliedBy(self::MONTHS_PER_YEAR)->dividedBy(config('payroll.factor'), 12, RoundingMode::HalfUp),
            self::BASIS_DAILY => BigDecimal::of($this->rate),
            default => BigDecimal::of($this->rate)->multipliedBy($hoursPerDay),
        };
    }
}
