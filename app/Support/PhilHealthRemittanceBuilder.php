<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\PayrollRunLine;
use Illuminate\Support\Collection;

/** The PhilHealth remittance list of a month: each employee's shares from the posted items, and the base the shares were taken on. */
class PhilHealthRemittanceBuilder
{
    private const TOTAL_KEYS = ['ee_share', 'er_share', 'total'];

    private const BASE_FLAG = 'is_philhealth_base';

    public function __construct(private readonly PayrollMonthSource $source) {}

    /** @return array<string, mixed> */
    public function build(bool $isDetailed): array
    {
        $linesByEmployee = $this->source->loadLines()->groupBy('employee_id');
        $rows = $this->source->loadEmployees()
            ->map(fn (Employee $employee) => $this->buildRow($employee, $linesByEmployee->get($employee->id, collect())))
            ->values()
            ->all();

        return [
            ...$this->source->describeHeader(),
            'employee_count' => count($rows),
            'employees' => $isDetailed ? $rows : null,
            'totals' => $this->sumTotals($rows),
            'tie_out' => (new PayrollLedgerTieOut($this->source->listRunIds(), $this->source->loadLines()))->build(),
        ];
    }

    /**
     * @param  Collection<int, PayrollRunLine>  $employeeLines
     * @return array<string, mixed>
     */
    private function buildRow(Employee $employee, Collection $employeeLines): array
    {
        $shares = PayrollMonthSource::sumAmountsByCode($employeeLines, [PayrollContributionCalculator::CODE_PHILHEALTH_EE, PayrollContributionCalculator::CODE_PHILHEALTH_ER]);
        $eeShare = $shares[PayrollContributionCalculator::CODE_PHILHEALTH_EE];
        $erShare = $shares[PayrollContributionCalculator::CODE_PHILHEALTH_ER];

        return [
            'employee' => $employee->describeForFiling(),
            'philhealth_no' => $employee->philhealth_no,
            'basic_salary' => AccountBalanceCalculator::formatAmount(PayrollMonthSource::sumFlaggedBase($employeeLines, self::BASE_FLAG)),
            'ee_share' => AccountBalanceCalculator::formatAmount($eeShare),
            'er_share' => AccountBalanceCalculator::formatAmount($erShare),
            'total' => AccountBalanceCalculator::formatAmount($eeShare->plus($erShare)),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, string>
     */
    private function sumTotals(array $rows): array
    {
        return array_combine(
            self::TOTAL_KEYS,
            array_map(fn (string $key) => AccountBalanceCalculator::formatAmount(PaymentAllocation::sumAmounts(array_column($rows, $key))), self::TOTAL_KEYS),
        );
    }
}
