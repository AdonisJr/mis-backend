<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\PreviousEmployerIncome;
use App\Models\TaxAnnualization;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** The annual tax of a year, per employee, as an annualization run would settle it now. One bulk query per figure kind. */
class AnnualizationPreviewBuilder
{
    private const BIR_LABEL = 'BIR withholding';

    private readonly WithholdingTaxCalculator $withholding;

    // throws the 422 when no BIR table is in force on the last day of the year
    public function __construct(private readonly int $year)
    {
        $yearEnd = CarbonImmutable::create($year, 12, 31);
        $withholding = WithholdingTaxCalculator::forPayDate($yearEnd);

        if ($withholding === null) {
            throw ValidationException::withMessages(['statutory_tables' => sprintf(PayrollRunContext::MISSING_TABLE_MESSAGE, self::BIR_LABEL, $yearEnd->toDateString())]);
        }

        $this->withholding = $withholding;
    }

    /** @return array<string, mixed> */
    public function buildHeader(): array
    {
        return ['year' => $this->year, 'withholding_version_id' => $this->withholding->getVersionId()];
    }

    /**
     * @param  Collection<int, Employee>  $employees  with their department
     * @return list<array<string, mixed>>
     */
    public function buildRows(Collection $employees): array
    {
        $employeeIds = $employees->pluck('id')->map(fn ($employeeId) => (int) $employeeId)->all();
        $linesByEmployee = PayrollRunLine::with('items')->whereIn('employee_id', $employeeIds)->lockedInPayYear($this->year)->get()->groupBy('employee_id');
        $incomes = PreviousEmployerIncome::whereIn('employee_id', $employeeIds)->where('year', $this->year)->get()->keyBy('employee_id');
        $storedResults = TaxAnnualization::with('run')->whereIn('employee_id', $employeeIds)->where('year', $this->year)->get()->keyBy('employee_id');
        $openIds = PayrollRun::listEmployeeIdsInRuns(self::queryOpenRunsIn($this->year), $employeeIds);

        return $employees->map(fn (Employee $employee) => [
            'employee' => $employee->describeBrief(),
            ...(new TaxAnnualizer($this->withholding, $linesByEmployee->get($employee->id, collect()), $incomes->get($employee->id)))->annualize(BigDecimal::zero()),
            'has_previous_employer' => $incomes->has($employee->id),
            'has_open_runs' => in_array($employee->id, $openIds, true),
            'stored' => $this->describeStored($storedResults->get($employee->id)),
        ])->values()->all();
    }

    /** @return Builder<PayrollRun> the runs still being edited that pay in the year */
    public static function queryOpenRunsIn(int $year): Builder
    {
        return PayrollRun::query()->editable()
            ->whereDate('payroll_runs.pay_date', '>=', sprintf('%04d-01-01', $year))
            ->whereDate('payroll_runs.pay_date', '<=', sprintf('%04d-12-31', $year));
    }

    /** @return array{payroll_run_id: int, run_number: string|null}|null */
    private function describeStored(?TaxAnnualization $stored): ?array
    {
        return $stored === null ? null : ['payroll_run_id' => $stored->payroll_run_id, 'run_number' => $stored->run->run_number];
    }
}
