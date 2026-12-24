<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListDailyRecordsRequest;
use App\Http\Requests\ShowOwnDailyRecordsRequest;
use App\Http\Resources\EmployeeDailyRecordResource;
use App\Http\Resources\PayPeriodResource;
use App\Http\Resources\TimekeepingEmployeeResource;
use App\Models\Employee;
use App\Models\EmployeeDailyRecord;
use App\Support\DailyRecordBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class DailyRecordController extends Controller
{
    use SearchesPaginatedLists;

    private const SEARCH_COLUMNS = ['employee_no', 'last_name', 'first_name'];

    public function listDailyRecords(ListDailyRecordsRequest $request): JsonResponse
    {
        $payPeriod = $request->findPayPeriod();
        [$dateFrom, $dateTo] = $request->resolveDateRange();
        $employeeQuery = $this->buildEmployeeQuery($request);
        $this->applySearch($employeeQuery, (string) $request->validated('search'));
        $employeePage = $employeeQuery->paginate();
        $builder = new DailyRecordBuilder($employeePage->getCollection(), $dateFrom, $dateTo);
        $builder->build();

        return response()->json([
            'pay_period' => $payPeriod === null ? null : PayPeriodResource::summarise($payPeriod),
            'dates' => $this->listDates($dateFrom, $dateTo),
            'employees' => $employeePage->getCollection()->map(fn (Employee $employee) => $this->buildEmployeeRow($builder, $employee))->all(),
            'meta' => $this->buildPageMeta($employeePage),
        ]);
    }

    public function listOwnDailyRecords(ShowOwnDailyRecordsRequest $request): JsonResponse
    {
        $payPeriod = $request->findPayPeriod();
        [$dateFrom, $dateTo] = $request->resolveDateRange();
        $employee = $request->findOwnEmployee()->load('department');
        $builder = new DailyRecordBuilder([$employee], $dateFrom, $dateTo);
        $builder->build();

        return response()->json([
            'pay_period' => $payPeriod === null ? null : PayPeriodResource::summarise($payPeriod),
            'dates' => $this->listDates($dateFrom, $dateTo),
            ...$this->buildEmployeeRow($builder, $employee),
        ]);
    }

    protected function getSearchColumns(): array
    {
        return self::SEARCH_COLUMNS;
    }

    /** @return Builder<Employee> */
    private function buildEmployeeQuery(ListDailyRecordsRequest $request): Builder
    {
        [$dateFrom, $dateTo] = $request->resolveDateRange();
        $payPeriod = $request->findPayPeriod();
        $employeeQuery = Employee::with('department')
            ->when($request->filled('department_id'), fn ($query) => $query->where('department_id', $request->validated('department_id')))
            ->when($request->filled('employee_id'), fn ($query) => $query->whereKey($request->validated('employee_id')))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id');

        if ($payPeriod !== null) {
            return $employeeQuery->whereIn('id', $payPeriod->findMemberEmployeeIds());
        }

        // a range covers staff with a work assignment by its end who were not separated before its start
        return $employeeQuery
            ->whereHas('workScheduleAssignments', fn ($query) => $query->whereDate('effective_from', '<=', $dateTo->toDateString()))
            ->where(fn ($query) => $query->whereNull('separation_date')->orWhereDate('separation_date', '>=', $dateFrom->toDateString()));
    }

    /** @return array<string, mixed> */
    private function buildEmployeeRow(DailyRecordBuilder $builder, Employee $employee): array
    {
        $records = $builder->findRecords($employee)->map(fn (EmployeeDailyRecord $record) => EmployeeDailyRecordResource::make($record)
            ->markLocked($builder->isLockedOn($employee, CarbonImmutable::parse($record->date))));

        return [
            'employee' => TimekeepingEmployeeResource::make($employee),
            'records' => $records->all(),
        ];
    }

    /** @return list<string> */
    private function listDates(CarbonImmutable $dateFrom, CarbonImmutable $dateTo): array
    {
        $dates = [];

        for ($date = $dateFrom; $date->lessThanOrEqualTo($dateTo); $date = $date->addDay()) {
            $dates[] = $date->toDateString();
        }

        return $dates;
    }
}
