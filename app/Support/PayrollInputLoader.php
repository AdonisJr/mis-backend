<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployeePaySchedule;
use App\Models\EmployeeRateChange;
use App\Models\EmployeeTimeLog;
use App\Models\EmployeeWorkSchedule;
use App\Models\Holiday;
use App\Models\PayItemType;
use App\Models\PayPeriod;
use App\Models\PayrollCarriedDay;
use App\Models\PayrollDeferral;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\PayrollRunMember;
use App\Models\PaySchedule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** All the reads of a computation, in bulk (the daily records are built by the existing builder, which upserts). */
class PayrollInputLoader
{
    /** @var array<int, PayItemType> */
    private array $typeCache = [];

    public function __construct(private readonly PayrollRunContext $context) {}

    /** @return list<int> the employees that get a line: the period's members, or the off-cycle picks, less the excluded */
    public function listEmployeeIds(): array
    {
        $run = $this->context->run;
        $memberRows = PayrollRunMember::where('payroll_run_id', $run->id)->get();
        $excludedIds = $memberRows->where('is_excluded', true)->pluck('employee_id')->all();

        if (! $run->isRegular()) {
            return $memberRows->where('is_excluded', false)->pluck('employee_id')->map(fn ($employeeId) => (int) $employeeId)->sort()->values()->all();
        }

        $period = $this->context->period;
        $memberIds = array_values(array_diff($period->findMemberEmployeeIds(), $excludedIds));

        return Employee::whereIn('id', $memberIds)
            ->where(fn ($query) => $query->whereNull('hire_date')->orWhereDate('hire_date', '<=', $period->end_date->toDateString()))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($employeeId) => (int) $employeeId)
            ->all();
    }

    /**
     * @param  list<int>  $employeeIds
     * @return Collection<int, PayrollEmployeeInputs> keyed by employee id
     */
    public function load(array $employeeIds): Collection
    {
        $employees = Employee::with('department')->whereIn('id', $employeeIds)->orderBy('id')->get();
        $isRegular = $this->context->run->isRegular();
        $records = $this->loadRecords($employees);
        $carried = $isRegular ? $this->loadCarriedDays($employeeIds) : collect();
        $carriedRecords = $this->loadCarriedRecords($employees, $carried);
        $rateChanges = EmployeeRateChange::whereIn('employee_id', $employeeIds)->orderBy('effective_date')->orderBy('id')->get()->groupBy('employee_id');
        $assignments = EmployeeWorkSchedule::with('workSchedule.days')->whereIn('employee_id', $employeeIds)->orderBy('effective_from')->orderBy('id')->get()->groupBy('employee_id');
        $paySchedules = $this->loadPaySchedules($employeeIds);
        $holidayTypes = $this->loadHolidayTypes($carried);
        $timeLogIds = $this->listEmployeesWithTimeLogs($employeeIds, [$this->context->period?->start_date, $this->context->asOf]);
        $carriedLogIds = $this->listEmployeesWithTimeLogs($employeeIds, [$this->findFirstCarriedDate($carried), $this->context->run->data_through]);
        $deferrals = $isRegular ? $this->loadDeferrals($employeeIds) : collect();
        $covered = $isRegular ? $this->loadCoveredDates($employeeIds) : [];
        $monthLines = $this->loadMonthLines($employeeIds);
        $adjustments = $this->context->run->adjustments()->with('payItemType')->whereIn('employee_id', $employeeIds)->orderBy('id')->get()->groupBy('employee_id');

        return $employees->mapWithKeys(fn (Employee $employee) => [$employee->id => new PayrollEmployeeInputs(
            employee: $employee,
            rateChanges: $rateChanges->get($employee->id, collect()),
            workAssignments: $assignments->get($employee->id, collect()),
            paySchedule: $paySchedules[$employee->id] ?? null,
            holidayTypes: $holidayTypes,
            records: $records->get($employee->id, collect()),
            hasTimeLogs: isset($timeLogIds[$employee->id]),
            coveredDates: $covered[$employee->id] ?? [],
            carriedDays: $carried->get($employee->id, collect()),
            carriedRecords: $carriedRecords->get($employee->id, collect()),
            hasCarriedTimeLogs: isset($carriedLogIds[$employee->id]),
            deferrals: $deferrals->get($employee->id, collect()),
            monthLines: $monthLines->get($employee->id, collect()),
            adjustments: $adjustments->get($employee->id, collect()),
            recurringItems: $isRegular ? $this->findRecurringItems($employee) : [],
            loanAmortizations: $isRegular ? $this->findLoanAmortizations($employee) : [],
        )]);
    }

    /** @param Collection<int, Employee> $employees */
    private function loadRecords(Collection $employees): Collection
    {
        $asOf = $this->context->asOf;

        if ($asOf === null || $employees->isEmpty()) {
            return collect();
        }

        return (new DailyRecordBuilder($employees, CarbonImmutable::instance($this->context->period->start_date), $asOf))->build();
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @param  Collection<int, Collection<int, PayrollCarriedDay>>  $carried
     */
    private function loadCarriedRecords(Collection $employees, Collection $carried): Collection
    {
        $firstDate = $this->findFirstCarriedDate($carried);
        $dataThrough = $this->context->run->data_through;

        if ($firstDate === null || $dataThrough === null) {
            return collect();
        }

        return (new DailyRecordBuilder($employees->whereIn('id', $carried->keys()->all()), $firstDate, CarbonImmutable::instance($dataThrough)))->build();
    }

    /** @param Collection<int, Collection<int, PayrollCarriedDay>> $carried */
    private function findFirstCarriedDate(Collection $carried): ?CarbonImmutable
    {
        $firstDate = $carried->flatten(1)->map(fn (PayrollCarriedDay $day) => $day->date->toDateString())->min();

        return $firstDate === null ? null : CarbonImmutable::parse($firstDate);
    }

    /**
     * @param  list<int>  $employeeIds
     * @return Collection<int, Collection<int, PayrollCarriedDay>>
     */
    private function loadCarriedDays(array $employeeIds): Collection
    {
        $dataThrough = $this->context->run->data_through;

        if ($dataThrough === null) {
            return collect();
        }

        return PayrollCarriedDay::whereIn('employee_id', $employeeIds)
            ->whereNull('settled_line_id')
            ->whereDate('date', '<=', $dataThrough->toDateString())
            ->orderBy('date')
            ->get()
            ->groupBy('employee_id');
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array<int, PaySchedule|null>
     */
    private function loadPaySchedules(array $employeeIds): array
    {
        if ($this->context->run->isRegular()) {
            $periodSchedule = $this->context->period->paySchedule;

            return array_fill_keys($employeeIds, $periodSchedule);
        }

        $assignments = EmployeePaySchedule::with('paySchedule')
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('effective_from', '<=', $this->context->payDate->toDateString())
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get();

        return $assignments->mapWithKeys(fn (EmployeePaySchedule $assignment) => [$assignment->employee_id => $assignment->paySchedule])->all();
    }

    /**
     * @param  Collection<int, Collection<int, PayrollCarriedDay>>  $carried
     * @return array<string, string> Y-m-d => pay holiday type
     */
    private function loadHolidayTypes(Collection $carried): array
    {
        if (! $this->context->run->isRegular()) {
            return [];
        }

        $rangeStart = $this->findFirstCarriedDate($carried)?->min($this->context->period->start_date) ?? $this->context->period->start_date;

        return Holiday::whereDate('date', '>=', $rangeStart->toDateString())
            ->whereDate('date', '<=', $this->context->period->end_date->toDateString())
            ->whereIn('type', Holiday::PAY_HOLIDAY_TYPES)
            ->get()
            ->mapWithKeys(fn (Holiday $holiday) => [$holiday->date->toDateString() => $holiday->type])
            ->all();
    }

    /**
     * @param  list<int>  $employeeIds
     * @param  array{0: ?CarbonInterface, 1: ?CarbonInterface}  $range  the first and last date to look at; a missing end means no look
     * @return array<int, true>
     */
    private function listEmployeesWithTimeLogs(array $employeeIds, array $range): array
    {
        [$dateFrom, $dateTo] = $range;

        if ($dateFrom === null || $dateTo === null) {
            return [];
        }

        return EmployeeTimeLog::whereIn('employee_id', $employeeIds)
            ->whereDate('date', '>=', $dateFrom->toDateString())
            ->whereDate('date', '<=', $dateTo->toDateString())
            ->distinct()
            ->pluck('employee_id')
            ->mapWithKeys(fn ($employeeId) => [(int) $employeeId => true])
            ->all();
    }

    /**
     * @param  list<int>  $employeeIds
     * @return Collection<int, Collection<int, PayrollDeferral>>
     */
    private function loadDeferrals(array $employeeIds): Collection
    {
        return PayrollDeferral::with('item')->whereIn('employee_id', $employeeIds)->whereNull('collected_line_id')->orderBy('id')->get()->groupBy('employee_id');
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array<int, array<string, true>> the dates another approved regular line already paid
     */
    private function loadCoveredDates(array $employeeIds): array
    {
        $period = $this->context->period;
        $coveredLines = PayrollRunLine::with('run.payPeriod')
            ->whereIn('employee_id', $employeeIds)
            ->whereHas('run', fn ($runQuery) => $runQuery->locking()
                ->where('type', PayrollRun::TYPE_REGULAR)
                ->whereKeyNot($this->context->run->id)
                ->whereHas('payPeriod', fn ($periodQuery) => $periodQuery
                    ->whereDate('start_date', '<=', $period->end_date->toDateString())
                    ->whereDate('end_date', '>=', $period->start_date->toDateString())))
            ->get();
        $covered = [];

        foreach ($coveredLines as $line) {
            $covered[$line->employee_id] = [...($covered[$line->employee_id] ?? []), ...array_fill_keys($this->listDates($line->run->payPeriod), true)];
        }

        return $covered;
    }

    /** @return list<string> every date of the period, as Y-m-d */
    private function listDates(PayPeriod $period): array
    {
        $dates = [];

        for ($date = CarbonImmutable::instance($period->start_date); $date->lessThanOrEqualTo($period->end_date); $date = $date->addDay()) {
            $dates[] = $date->toDateString();
        }

        return $dates;
    }

    /**
     * @param  list<int>  $employeeIds
     * @return Collection<int, Collection<int, PayrollRunLine>>
     */
    private function loadMonthLines(array $employeeIds): Collection
    {
        $run = $this->context->run;

        return PayrollRunLine::with(['items', 'run'])
            ->whereIn('employee_id', $employeeIds)
            ->whereHas('run', fn ($runQuery) => $runQuery->locking()->whereDate('month_start', $run->month_start->toDateString())->whereKeyNot($run->id))
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id');
    }

    /** @return list<array<string, mixed>> */
    private function findRecurringItems(Employee $employee): array
    {
        $items = (new PayrollInputFinder($employee, $this->context->period))->findRecurringItems();

        return $this->attachTypes($items);
    }

    /** @return list<array<string, mixed>> */
    private function findLoanAmortizations(Employee $employee): array
    {
        return $this->attachTypes((new PayrollInputFinder($employee, $this->context->period))->findLoanAmortizations());
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function attachTypes(array $entries): array
    {
        return array_map(fn (array $entry) => [...$entry, 'kind' => $entry['kind'] ?? PayItemType::KIND_DEDUCTION, 'pay_item_type' => $this->typeCache[$entry['pay_item_type_id']] ??= PayItemType::find($entry['pay_item_type_id'])], $entries);
    }
}
