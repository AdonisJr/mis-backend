<?php

namespace App\Support;

use App\Models\EmployeeDailyRecord;
use App\Models\Holiday;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/** What one date of a pay period means for one employee's pay. */
final class PayrollDay
{
    public const CLASS_ORDINARY = 'ordinary';

    public const CLASS_REST_DAY = 'rest_day';

    public const CLASS_SPECIAL = 'special';

    public const CLASS_SPECIAL_REST_DAY = 'special_rest_day';

    public const CLASS_REGULAR_HOLIDAY = 'regular_holiday';

    public const CLASS_REGULAR_HOLIDAY_REST_DAY = 'regular_holiday_rest_day';

    private const HALF = '0.5';

    private const MINUTES_PER_HOUR = 60;

    private const HOURS_SCALE = 10;

    /**
     * @param  ?string  $holidayType  a pay holiday type of the date, or null
     * @param  ?EmployeeDailyRecord  $record  the stored record; null for an assumed date with none
     */
    public function __construct(
        public readonly CarbonImmutable $date,
        public readonly bool $isPayable,
        public readonly int $scheduledMinutes,
        public readonly ?string $holidayType,
        public readonly ?EmployeeDailyRecord $record,
        public readonly bool $isAssumed,
        public readonly ?PayrollRate $rate,
        public readonly bool $isAbsenceWaived,
    ) {}

    public function isScheduled(): bool
    {
        return $this->scheduledMinutes > 0;
    }

    public function isRegularHoliday(): bool
    {
        return $this->holidayType === Holiday::TYPE_REGULAR;
    }

    // the share of a day's basic pay for daily and hourly staff: 1, 0.5 or 0
    public function countPaidShare(): BigDecimal
    {
        if (! $this->isPayable) {
            return BigDecimal::zero();
        }

        if ($this->holidayType !== null) {
            return BigDecimal::of($this->isRegularHoliday() ? 1 : 0);
        }

        if ($this->isAssumed || $this->isAbsenceWaived) {
            return BigDecimal::of($this->isScheduled() ? 1 : 0);
        }

        return $this->countRecordedPaidShare();
    }

    // the share of the day that was absent, for the absences figure
    public function countAbsentShare(): BigDecimal
    {
        $isAbsent = $this->isPayable && ! $this->isAssumed && ! $this->isAbsenceWaived && $this->record?->status === EmployeeDailyRecord::STATUS_ABSENT;

        if (! $isAbsent) {
            return BigDecimal::zero();
        }

        return $this->record->is_half_day_leave ? BigDecimal::of(self::HALF) : BigDecimal::one();
    }

    // a late or undertime figure never exceeds the day's scheduled minutes
    public function countTardyMinutes(): int
    {
        if (! $this->isPayable || $this->isAssumed || $this->record === null) {
            return 0;
        }

        return min($this->record->late_minutes + $this->record->undertime_minutes, $this->scheduledMinutes);
    }

    // a regular holiday on a rest day has no scheduled hours, so it pays the standard day
    public function countHours(): BigDecimal
    {
        if (! $this->isScheduled()) {
            return BigDecimal::of(config('payroll.hours_per_day'));
        }

        return BigDecimal::of($this->scheduledMinutes)->dividedBy(self::MINUTES_PER_HOUR, self::HOURS_SCALE, RoundingMode::HalfUp);
    }

    public function countOvertimeMinutes(): int
    {
        return $this->isPayable && ! $this->isAssumed ? (int) $this->record?->overtime_minutes : 0;
    }

    public function findPremiumClass(): ?string
    {
        if ($this->isAssumed || $this->record === null || $this->countOvertimeMinutes() === 0) {
            return null;
        }

        return match ($this->record->status) {
            EmployeeDailyRecord::STATUS_PRESENT => self::CLASS_ORDINARY,
            EmployeeDailyRecord::STATUS_REST_DAY => self::CLASS_REST_DAY,
            EmployeeDailyRecord::STATUS_HOLIDAY => $this->findHolidayClass(),
            default => null,
        };
    }

    // basic pay already covers the date, so its premium loses 100 percent: monthly on a scheduled holiday, daily and hourly on any regular holiday
    public function isBasePaid(): bool
    {
        if ($this->rate?->getBasis() === PayrollRate::BASIS_MONTHLY) {
            return $this->holidayType !== null && $this->isScheduled();
        }

        return $this->isRegularHoliday();
    }

    private function countRecordedPaidShare(): BigDecimal
    {
        $status = $this->record->status;

        if (in_array($status, [EmployeeDailyRecord::STATUS_PRESENT, EmployeeDailyRecord::STATUS_ON_LEAVE], true)) {
            return BigDecimal::one();
        }

        if ($status === EmployeeDailyRecord::STATUS_ABSENT && $this->record->is_half_day_leave) {
            return BigDecimal::of(self::HALF);
        }

        return BigDecimal::zero();
    }

    private function findHolidayClass(): string
    {
        if ($this->isRegularHoliday()) {
            return $this->isScheduled() ? self::CLASS_REGULAR_HOLIDAY : self::CLASS_REGULAR_HOLIDAY_REST_DAY;
        }

        return $this->isScheduled() ? self::CLASS_SPECIAL : self::CLASS_SPECIAL_REST_DAY;
    }
}
