<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployeeDailyRecord;
use App\Models\PayPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** The per-member timekeeping figures of a pay period; MIS-54 builds this before it sets the period in payroll. */
class TimekeepingSummaryBuilder
{
    /** the overtime type is the day's status: a present workday is regular overtime */
    private const OVERTIME_TYPE_BY_STATUS = [
        EmployeeDailyRecord::STATUS_PRESENT => 'regular',
        EmployeeDailyRecord::STATUS_REST_DAY => 'rest_day',
        EmployeeDailyRecord::STATUS_HOLIDAY => 'holiday',
    ];

    public function __construct(private readonly PayPeriod $payPeriod) {}

    // yesterday at the latest, so today's open day never adds an absence or a missing out; null while the period has no finished day
    public function findAsOf(): ?CarbonImmutable
    {
        $yesterday = CarbonImmutable::yesterday();

        if ($yesterday->lessThan($this->payPeriod->start_date)) {
            return null;
        }

        return $yesterday->min($this->payPeriod->end_date->toImmutable());
    }

    /**
     * @return list<array{employee: Employee, days_worked: int, absences: int, rest_days: int, holidays: int, on_leave_days: int|float, late_minutes: int, undertime_minutes: int, overtime_minutes: array{regular: int, rest_day: int, holiday: int}, missing_out_days: int, is_locked: bool}>
     */
    public function build(): array
    {
        $members = Employee::with('department')
            ->whereIn('id', $this->payPeriod->findMemberEmployeeIds())
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id')
            ->get();
        $asOf = $this->findAsOf();
        $recordsByEmployee = $asOf === null ? collect() : (new DailyRecordBuilder($members, $this->payPeriod->start_date->toImmutable(), $asOf))->build();

        return $members->map(fn (Employee $employee) => $this->summariseEmployee($employee, $recordsByEmployee->get($employee->id, collect())))->all();
    }

    /**
     * @param  Collection<string, EmployeeDailyRecord>  $records
     * @return array{employee: Employee, days_worked: int, absences: int, rest_days: int, holidays: int, on_leave_days: int|float, late_minutes: int, undertime_minutes: int, overtime_minutes: array{regular: int, rest_day: int, holiday: int}, missing_out_days: int, is_locked: bool}
     */
    private function summariseEmployee(Employee $employee, Collection $records): array
    {
        return [
            'employee' => $employee,
            'days_worked' => $this->countStatus($records, EmployeeDailyRecord::STATUS_PRESENT),
            'absences' => $this->countStatus($records, EmployeeDailyRecord::STATUS_ABSENT),
            'rest_days' => $this->countStatus($records, EmployeeDailyRecord::STATUS_REST_DAY),
            'holidays' => $this->countStatus($records, EmployeeDailyRecord::STATUS_HOLIDAY),
            'on_leave_days' => $this->countLeaveDays($records),
            'late_minutes' => (int) $records->sum('late_minutes'),
            'undertime_minutes' => (int) $records->sum('undertime_minutes'),
            'overtime_minutes' => $this->sumOvertime($records),
            'missing_out_days' => $records->where('is_missing_out', true)->count(),
            'is_locked' => ! $this->payPeriod->isOpen(),
        ];
    }

    // a half-day leave date counts 0.5; the figure is a whole number unless a half remains
    /** @param Collection<string, EmployeeDailyRecord> $records */
    private function countLeaveDays(Collection $records): int|float
    {
        $leaveDays = $this->countStatus($records, EmployeeDailyRecord::STATUS_ON_LEAVE) + $records->where('is_half_day_leave', true)->count() / 2;

        return floor($leaveDays) === $leaveDays ? (int) $leaveDays : $leaveDays;
    }

    /** @param Collection<string, EmployeeDailyRecord> $records */
    private function countStatus(Collection $records, string $status): int
    {
        return $records->where('status', $status)->count();
    }

    /**
     * @param  Collection<string, EmployeeDailyRecord>  $records
     * @return array{regular: int, rest_day: int, holiday: int}
     */
    private function sumOvertime(Collection $records): array
    {
        $overtimeMinutes = ['regular' => 0, 'rest_day' => 0, 'holiday' => 0];

        foreach (self::OVERTIME_TYPE_BY_STATUS as $status => $overtimeType) {
            $overtimeMinutes[$overtimeType] = (int) $records->where('status', $status)->sum('overtime_minutes');
        }

        return $overtimeMinutes;
    }
}
