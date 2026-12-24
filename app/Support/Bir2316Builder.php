<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployerProfile;
use App\Models\PayrollRunLine;
use App\Models\PreviousEmployerIncome;
use App\Models\TaxAnnualization;
use Illuminate\Support\Collection;

/** The BIR 2316 figures of a tax year, one row per employee with a posted line in it; the alphalist groups the same rows. */
class Bir2316Builder
{
    public const SCHEDULE_SEPARATED = 'separated';

    public const SCHEDULE_MINIMUM_WAGE = 'minimum_wage';

    public const SCHEDULE_WITH_PREVIOUS = 'with_previous_employer';

    public const SCHEDULE_WITHOUT_PREVIOUS = 'without_previous_employer';

    private const TOTAL_KEYS = ['gross_compensation', 'taxable_compensation', 'tax_withheld'];

    private const YEAR_START_FORMAT = '%04d-01-01';

    private const YEAR_END_FORMAT = '%04d-12-31';

    private ?PayrollTaxYearSource $source = null;

    /** @var Collection<int, PreviousEmployerIncome>|null */
    private ?Collection $previousIncomes = null;

    /** @param list<int>|null $employeeIds */
    public function __construct(private readonly int $year, private readonly ?array $employeeIds) {}

    /** @return array<string, mixed> */
    public function build(bool $isDetailed): array
    {
        $rows = $this->buildRows();

        return [
            'year' => $this->year,
            'employer' => EmployerProfile::findCurrent()->describeHeader(),
            'employee_count' => count($rows),
            'employees' => $isDetailed ? $rows : null,
            'totals' => $this->sumTotals($rows),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function buildRows(): array
    {
        $linesByEmployee = $this->loadSource()->loadLines()->groupBy('employee_id');
        $annualizations = $this->loadSource()->loadAnnualizations();
        $rows = [];

        foreach ($this->loadSource()->loadEmployees($this->employeeIds) as $employee) {
            $rows[] = $this->buildRow($employee, $linesByEmployee->get($employee->id), $annualizations->get($employee->id));
        }

        return $rows;
    }

    private function loadSource(): PayrollTaxYearSource
    {
        return $this->source ??= new PayrollTaxYearSource($this->year);
    }

    /** @return Collection<int, PreviousEmployerIncome> */
    private function loadPreviousIncomes(): Collection
    {
        return $this->previousIncomes ??= $this->loadSource()->loadPreviousIncomes();
    }

    /**
     * @param  Collection<int, PayrollRunLine>  $lines
     * @return array<string, mixed>
     */
    private function buildRow(Employee $employee, Collection $lines, ?TaxAnnualization $annualization): array
    {
        $breakdown = (new PayrollCompensationBreakdown)->addLines($lines);
        $period = $this->describePeriod($employee);

        return [
            'employee' => $employee->describeForFiling(),
            'address' => $employee->address,
            'tin' => $employee->tin,
            'schedule' => $this->resolveSchedule($employee, $lines),
            'period_from' => $period['from'],
            'period_to' => $period['to'],
            'separation_date' => $employee->separation_date?->toDateString(),
            'is_minimum_wage_earner' => $this->isAllMinimumWage($lines),
            'is_annualized' => $annualization !== null,
            'present' => [...$breakdown->describe(), 'tax_withheld' => AccountBalanceCalculator::formatAmount($breakdown->sumTaxWithheld())],
            'previous' => $this->describePrevious($this->loadPreviousIncomes()->get($employee->id)),
            'annual' => $this->describeAnnual($annualization),
        ];
    }

    // the first rule that fits wins: separated in the year, minimum wage all year, previous employer, none
    /** @param Collection<int, PayrollRunLine> $lines */
    private function resolveSchedule(Employee $employee, Collection $lines): string
    {
        $separationDate = $employee->separation_date?->toDateString();
        $isSeparatedInYear = $separationDate !== null
            && $separationDate >= sprintf(self::YEAR_START_FORMAT, $this->year)
            && $separationDate <= sprintf(self::YEAR_END_FORMAT, $this->year);

        return match (true) {
            $isSeparatedInYear => self::SCHEDULE_SEPARATED,
            $this->isAllMinimumWage($lines) => self::SCHEDULE_MINIMUM_WAGE,
            $this->loadPreviousIncomes()->has($employee->id) => self::SCHEDULE_WITH_PREVIOUS,
            default => self::SCHEDULE_WITHOUT_PREVIOUS,
        };
    }

    /** @param Collection<int, PayrollRunLine> $lines */
    private function isAllMinimumWage(Collection $lines): bool
    {
        return $lines->isNotEmpty() && $lines->every(fn (PayrollRunLine $line) => $line->is_minimum_wage_earner);
    }

    /** @return array{from: string, to: string} */
    private function describePeriod(Employee $employee): array
    {
        $yearStart = sprintf(self::YEAR_START_FORMAT, $this->year);
        $yearEnd = sprintf(self::YEAR_END_FORMAT, $this->year);
        $hireDate = $employee->hire_date?->toDateString();
        $separationDate = $employee->separation_date?->toDateString();

        return [
            'from' => $hireDate !== null && $hireDate > $yearStart ? $hireDate : $yearStart,
            'to' => $separationDate !== null && $separationDate >= $yearStart && $separationDate <= $yearEnd ? $separationDate : $yearEnd,
        ];
    }

    /** @return array<string, string|null>|null */
    private function describePrevious(?PreviousEmployerIncome $income): ?array
    {
        if ($income === null) {
            return null;
        }

        return [
            'employer_name' => $income->employer_name,
            'employer_tin' => $income->employer_tin,
            'taxable_compensation' => $income->taxable_compensation,
            'non_taxable_compensation' => $income->non_taxable_compensation,
            'tax_withheld' => $income->tax_withheld,
        ];
    }

    /** @return array<string, string>|null */
    private function describeAnnual(?TaxAnnualization $annualization): ?array
    {
        if ($annualization === null) {
            return null;
        }

        return [
            'taxable_compensation' => $annualization->annual_taxable_compensation,
            'tax_due' => $annualization->annual_tax_due,
            'total_tax_withheld' => $annualization->total_tax_withheld,
            'additional_tax' => $annualization->additional_tax,
            'tax_refund' => $annualization->tax_refund,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int|string>
     */
    private function sumTotals(array $rows): array
    {
        $presentRows = array_column($rows, 'present');
        $totals = ['not_annualized_count' => count(array_filter($rows, fn (array $row) => ! $row['is_annualized']))];

        foreach (self::TOTAL_KEYS as $key) {
            $totals[$key] = AccountBalanceCalculator::formatAmount(PaymentAllocation::sumAmounts(array_column($presentRows, $key)));
        }

        return $totals;
    }
}
