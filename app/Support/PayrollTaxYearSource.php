<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\PayrollRunLine;
use App\Models\PreviousEmployerIncome;
use App\Models\TaxAnnualization;
use Illuminate\Support\Collection;

/** The posted lines of one tax year, with their employees, annualizations and previous-employer incomes: the source of the annual government reports. */
class PayrollTaxYearSource
{
    /** @var Collection<int, PayrollRunLine>|null */
    private ?Collection $lines = null;

    public function __construct(private readonly int $year) {}

    /** @return Collection<int, PayrollRunLine> */
    public function loadLines(): Collection
    {
        return $this->lines ??= PayrollRunLine::query()
            ->postedInTaxYear($this->year)
            ->with(['items', 'run'])
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  list<int>|null  $employeeIds
     * @return Collection<int, Employee> keyed by id, in the report order
     */
    public function loadEmployees(?array $employeeIds): Collection
    {
        $employeeQuery = Employee::query()->whereKey($this->loadLines()->pluck('employee_id')->unique()->values());

        if ($employeeIds !== null) {
            $employeeQuery->whereKey($employeeIds);
        }

        return $employeeQuery->orderBy('last_name')->orderBy('first_name')->orderBy('id')->get()->keyBy('id');
    }

    /** @return Collection<int, TaxAnnualization> keyed by employee id */
    public function loadAnnualizations(): Collection
    {
        return TaxAnnualization::query()->where('year', $this->year)->get()->keyBy('employee_id');
    }

    /** @return Collection<int, PreviousEmployerIncome> keyed by employee id */
    public function loadPreviousIncomes(): Collection
    {
        return PreviousEmployerIncome::query()->where('year', $this->year)->get()->keyBy('employee_id');
    }
}
