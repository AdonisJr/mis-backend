<?php

namespace App\Support;

use App\Models\PaySchedule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class PayPeriodGenerator
{
    private const MONTHS_PER_YEAR = 12;

    private const DAYS_PER_WEEK = 7;

    private const SATURDAY = 6;

    private const SUNDAY = 7;

    private readonly HolidayCalendar $holidayCalendar;

    public function __construct(private readonly PaySchedule $schedule)
    {
        $this->holidayCalendar = app(HolidayCalendar::class);
    }

    /** @return list<array{start_date: string, end_date: string, pay_date: string, cutoff_index: int}> */
    public function buildPeriodsForYear(int $year): array
    {
        $yearPeriods = [];

        for ($month = 1; $month <= self::MONTHS_PER_YEAR; $month++) {
            $yearPeriods = [...$yearPeriods, ...$this->buildPeriodsForMonth(CarbonImmutable::create($year, $month, 1))];
        }

        return $yearPeriods;
    }

    /** @return list<array{start_date: string, end_date: string, pay_date: string, cutoff_index: int}> a period belongs to the month of its end date */
    public function buildPeriodsForMonth(CarbonInterface $monthStart): array
    {
        $firstOfMonth = CarbonImmutable::instance($monthStart)->startOfMonth();
        $periods = match ($this->schedule->frequency) {
            PaySchedule::FREQUENCY_SEMI_MONTHLY => $this->buildSemiMonthlyPeriods($firstOfMonth),
            PaySchedule::FREQUENCY_MONTHLY => $this->buildMonthlyPeriods($firstOfMonth),
            PaySchedule::FREQUENCY_WEEKLY => $this->buildWeeklyPeriods($firstOfMonth),
        };

        return array_map(fn (array $period, int $position) => [...$period, 'cutoff_index' => $position + 1], $periods, array_keys($periods));
    }

    public function countPeriodsInMonth(CarbonInterface $monthStart): int
    {
        return count($this->buildPeriodsForMonth($monthStart));
    }

    /** @return list<array{start_date: string, end_date: string, pay_date: string}> */
    private function buildSemiMonthlyPeriods(CarbonImmutable $firstOfMonth): array
    {
        $firstCutoffEnd = $firstOfMonth->day($this->schedule->first_cutoff_end_day);

        return [
            $this->buildPeriod($firstOfMonth, $firstCutoffEnd),
            $this->buildPeriod($firstCutoffEnd->addDay(), $firstOfMonth->endOfMonth()),
        ];
    }

    /** @return list<array{start_date: string, end_date: string, pay_date: string}> */
    private function buildMonthlyPeriods(CarbonImmutable $firstOfMonth): array
    {
        return [$this->buildPeriod($firstOfMonth, $firstOfMonth->endOfMonth())];
    }

    /** @return list<array{start_date: string, end_date: string, pay_date: string}> */
    private function buildWeeklyPeriods(CarbonImmutable $firstOfMonth): array
    {
        $weeklyPeriods = [];
        $lastOfMonth = $firstOfMonth->endOfMonth()->startOfDay();
        $weekEnd = $firstOfMonth;

        while ($weekEnd->dayOfWeekIso !== $this->schedule->pay_weekday) {
            $weekEnd = $weekEnd->addDay();
        }

        for (; $weekEnd->lessThanOrEqualTo($lastOfMonth); $weekEnd = $weekEnd->addDays(self::DAYS_PER_WEEK)) {
            $weeklyPeriods[] = $this->buildPeriod($weekEnd->subDays(self::DAYS_PER_WEEK - 1), $weekEnd);
        }

        return $weeklyPeriods;
    }

    /** @return array{start_date: string, end_date: string, pay_date: string} */
    private function buildPeriod(CarbonInterface $startDate, CarbonInterface $endDate): array
    {
        return [
            'start_date' => $startDate->toDateString(),
            'end_date' => $endDate->toDateString(),
            'pay_date' => $this->resolvePayDate($endDate),
        ];
    }

    private function resolvePayDate(CarbonInterface $endDate): string
    {
        $payDate = CarbonImmutable::instance($endDate)->startOfDay();

        while (in_array($payDate->dayOfWeekIso, [self::SATURDAY, self::SUNDAY], true) || $this->holidayCalendar->isHoliday($payDate)) {
            $payDate = $payDate->subDay();
        }

        return $payDate->toDateString();
    }
}
