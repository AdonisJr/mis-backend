<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\Holiday;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Counts the dates of a leave range that are working dates for one employee: assigned schedule day, no pay holiday, not past separation. */
class LeaveDayCounter
{
    private const DATE_FORMAT = 'Y-m-d';

    private const FULL_DAY = '1.00';

    private const HALF_DAY = '0.50';

    private const SCALE = 2;

    /** @var Collection<int, EmployeeWorkSchedule> */
    private Collection $assignments;

    /** @var array<string, true> */
    private array $holidayDates = [];

    public function __construct(private readonly Employee $employee)
    {
        $this->assignments = collect();
    }

    /** @return list<string> the working dates (Y-m-d) from the start to the end date, inclusive */
    public function listWorkingDates(CarbonImmutable $startDate, CarbonImmutable $endDate): array
    {
        $this->loadInputs($startDate, $endDate);
        $workingDates = [];

        for ($date = $startDate; $date->lessThanOrEqualTo($endDate); $date = $date->addDay()) {
            if ($this->isWorkingDate($date)) {
                $workingDates[] = $date->format(self::DATE_FORMAT);
            }
        }

        return $workingDates;
    }

    /**
     * @param  list<string>  $workingDates
     * @return array<int, string> the days of each calendar year, year ascending, as 2-decimal strings
     */
    public static function buildDaysByYear(array $workingDates, ?string $halfDayPortion): array
    {
        $dayWeight = BigDecimal::of($halfDayPortion === null ? self::FULL_DAY : self::HALF_DAY);
        $daysByYear = [];

        foreach ($workingDates as $workingDate) {
            $year = (int) substr($workingDate, 0, 4);
            $daysByYear[$year] = ($daysByYear[$year] ?? BigDecimal::zero())->plus($dayWeight);
        }

        ksort($daysByYear);

        return array_map(fn (BigDecimal $days) => (string) $days->toScale(self::SCALE), $daysByYear);
    }

    /** @param array<int|string, string> $daysByYear */
    public static function sumDays(array $daysByYear): string
    {
        $totalDays = BigDecimal::zero();

        foreach ($daysByYear as $days) {
            $totalDays = $totalDays->plus($days);
        }

        return (string) $totalDays->toScale(self::SCALE);
    }

    private function loadInputs(CarbonImmutable $startDate, CarbonImmutable $endDate): void
    {
        $this->assignments = EmployeeWorkSchedule::where('employee_id', $this->employee->id)
            ->whereDate('effective_from', '<=', $endDate->toDateString())
            ->with('workSchedule.days')
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get();
        $this->holidayDates = Holiday::whereDate('date', '>=', $startDate->toDateString())
            ->whereDate('date', '<=', $endDate->toDateString())
            ->whereIn('type', Holiday::PAY_HOLIDAY_TYPES)
            ->get()
            ->mapWithKeys(fn (Holiday $holiday) => [$holiday->date->toDateString() => true])
            ->all();
    }

    private function isWorkingDate(CarbonImmutable $date): bool
    {
        $dateKey = $date->format(self::DATE_FORMAT);

        if (isset($this->holidayDates[$dateKey]) || $this->isAfterSeparation($dateKey)) {
            return false;
        }

        $assignment = $this->assignments->last(fn (EmployeeWorkSchedule $candidate) => $candidate->effective_from->toDateString() <= $dateKey);

        return $assignment?->workSchedule->findDayFor($date) !== null;
    }

    private function isAfterSeparation(string $dateKey): bool
    {
        return $this->employee->separation_date !== null && $dateKey > $this->employee->separation_date->toDateString();
    }
}
