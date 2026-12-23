<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\PayrollRunLine;
use App\Models\TaxExemptionCeiling;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** The 13th month figures of a year, per employee, as the run would pay them. One bulk query per figure kind. */
class ThirteenthMonthPreviewBuilder
{
    private const ELIGIBILITY_MONTH = 12;

    private const ELIGIBILITY_DAY = 24;

    private readonly TaxExemptionCeiling $ceiling;

    private readonly CarbonImmutable $eligibilityDate;

    // throws the 422 when no ceiling is in force on the last day of the year
    public function __construct(private readonly int $year, private readonly ?int $percent)
    {
        $yearEnd = CarbonImmutable::create($year, 12, 31);
        $ceiling = TaxExemptionCeiling::findInForce(TaxExemptionCeiling::KEY_THIRTEENTH_MONTH_AND_OTHER_BENEFITS, $yearEnd);

        if ($ceiling === null) {
            throw ValidationException::withMessages(['tax_exemption_ceilings' => sprintf(PayrollRunContext::MISSING_CEILING_MESSAGE, $yearEnd->toDateString())]);
        }

        $this->ceiling = $ceiling;
        $this->eligibilityDate = CarbonImmutable::create($year, self::ELIGIBILITY_MONTH, self::ELIGIBILITY_DAY)->subMonthNoOverflow();
    }

    /** @return array<string, mixed> */
    public function buildHeader(): array
    {
        return [
            'year' => $this->year,
            'eligibility_date' => $this->eligibilityDate->toDateString(),
            'ceiling' => (string) $this->ceiling->amount,
            'percent' => $this->percent,
        ];
    }

    /**
     * @param  Collection<int, Employee>  $employees  with their department
     * @return list<array<string, mixed>>
     */
    public function buildRows(Collection $employees): array
    {
        $linesByEmployee = PayrollRunLine::with('items')->whereIn('employee_id', $employees->pluck('id'))->lockedInPayYear($this->year)->get()->groupBy('employee_id');

        return $employees->map(fn (Employee $employee) => $this->buildRow($employee, $linesByEmployee->get($employee->id, collect())))->values()->all();
    }

    /** @param Collection<int, PayrollRunLine> $yearLines */
    private function buildRow(Employee $employee, Collection $yearLines): array
    {
        $calculator = new ThirteenthMonthCalculator(PayrollYearEndEarnings::buildYearItems($yearLines), (string) $this->ceiling->amount);
        $figures = $calculator->describe($this->percent);

        return [
            'employee' => $employee->describeBrief(),
            'hire_date' => $employee->hire_date?->toDateString(),
            'is_eligible' => $employee->hire_date === null || $employee->hire_date->toDateString() <= $this->eligibilityDate->toDateString(),
            ...array_slice($figures, 0, 5),
            'exempt_paid_to_date' => AssessmentCalculator::formatMoney($calculator->sumExemptPaid()),
            ...array_slice($figures, 5),
        ];
    }
}
