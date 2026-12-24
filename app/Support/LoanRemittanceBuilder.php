<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\PayItemType;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use App\Models\StatutoryTableVersion;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/** The SSS and Pag-IBIG loan deductions of a month, one row per loan; only the posted amount counts, never a deferred part. */
class LoanRemittanceBuilder
{
    public const AGENCY_BY_CODE = [
        PayItemType::CODE_SSS_LOAN => StatutoryTableVersion::AGENCY_SSS,
        PayItemType::CODE_PAGIBIG_LOAN => StatutoryTableVersion::AGENCY_PAGIBIG,
    ];

    public const AGENCIES = [StatutoryTableVersion::AGENCY_SSS, StatutoryTableVersion::AGENCY_PAGIBIG];

    private const NUMBER_FIELD_BY_AGENCY = [
        StatutoryTableVersion::AGENCY_SSS => 'sss_no',
        StatutoryTableVersion::AGENCY_PAGIBIG => 'pagibig_mid',
    ];

    public function __construct(private readonly PayrollMonthSource $source, private readonly ?string $agency) {}

    /** @return array<string, mixed> */
    public function build(bool $isDetailed): array
    {
        $employees = $this->source->loadEmployees();
        $rows = $this->buildRows($employees);

        return [
            'month' => $this->source->getMonthKey(),
            'run_count' => $this->source->listRunIds()->count(),
            'agency' => $this->agency,
            'employer' => $this->source->describeHeader()['employer'],
            'employee_count' => count(array_unique(array_map(fn (array $row) => $row['employee']['id'], $rows))),
            'employees' => $isDetailed ? $rows : null,
            'totals' => $this->sumTotals($rows),
            'tie_out' => (new PayrollLedgerTieOut($this->source->listRunIds(), $this->source->loadLines()))->build(),
        ];
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return list<array<string, mixed>>
     */
    private function buildRows(Collection $employees): array
    {
        $agencyByTypeId = $this->loadAgenciesByTypeId();
        $loanGroups = $this->listLoanItems($agencyByTypeId);
        $loans = EmployeeLoan::query()->whereKey($loanGroups->keys())->get()->keyBy('id');
        $rows = [];

        foreach ($employees as $employee) {
            $employeeGroups = $loanGroups->filter(fn (array $group) => $group['employee_id'] === $employee->id);
            array_push($rows, ...$this->buildEmployeeRows($employee, $employeeGroups, $loans));
        }

        return $rows;
    }

    /**
     * @param  Collection<int, array{employee_id: int, agency: string, amount: BigDecimal}>  $employeeGroups  keyed by loan id
     * @param  Collection<int, EmployeeLoan>  $loans
     * @return list<array<string, mixed>>
     */
    private function buildEmployeeRows(Employee $employee, Collection $employeeGroups, Collection $loans): array
    {
        $orderedGroups = $employeeGroups->sortBy(fn (array $group, int $loanId) => [array_search($group['agency'], self::AGENCIES, true), $loanId]);
        $rows = [];

        foreach ($orderedGroups as $loanId => $group) {
            $loan = $loans->get($loanId);
            $rows[] = [
                'employee' => $employee->describeForFiling(),
                'agency' => $group['agency'],
                'agency_number' => $employee->{self::NUMBER_FIELD_BY_AGENCY[$group['agency']]},
                'loan' => ['id' => $loan->id, 'principal' => $loan->principal, 'start_date' => $loan->start_date->toDateString(), 'balance' => $loan->balance],
                'amount' => AccountBalanceCalculator::formatAmount($group['amount']),
            ];
        }

        return $rows;
    }

    /** @return Collection<int, string> the agency of each remitted loan type id, limited to the agency filter */
    private function loadAgenciesByTypeId(): Collection
    {
        return PayItemType::query()
            ->whereIn('code', PayItemType::REMITTED_LOAN_CODES)
            ->get(['id', 'code'])
            ->mapWithKeys(fn (PayItemType $type) => [$type->id => self::AGENCY_BY_CODE[$type->code]])
            ->when($this->agency !== null, fn (Collection $agencies) => $agencies->filter(fn (string $agency) => $agency === $this->agency));
    }

    /**
     * @param  Collection<int, string>  $agencyByTypeId
     * @return Collection<int, array{employee_id: int, agency: string, amount: BigDecimal}> keyed by loan id
     */
    private function listLoanItems(Collection $agencyByTypeId): Collection
    {
        $groups = [];

        foreach ($this->source->loadLines() as $line) {
            $groups = $this->addLineItems($groups, $line, $agencyByTypeId);
        }

        return collect($groups);
    }

    /**
     * @param  array<int, array{employee_id: int, agency: string, amount: BigDecimal}>  $groups
     * @param  Collection<int, string>  $agencyByTypeId
     * @return array<int, array{employee_id: int, agency: string, amount: BigDecimal}>
     */
    private function addLineItems(array $groups, PayrollRunLine $line, Collection $agencyByTypeId): array
    {
        $loanItems = $line->items->filter(fn (PayrollRunItem $item) => $item->kind === PayrollRunItem::KIND_DEDUCTION
            && $item->employee_loan_id !== null
            && $agencyByTypeId->has($item->pay_item_type_id));

        foreach ($loanItems as $item) {
            $groups[$item->employee_loan_id] ??= ['employee_id' => $line->employee_id, 'agency' => $agencyByTypeId->get($item->pay_item_type_id), 'amount' => BigDecimal::zero()];
            $groups[$item->employee_loan_id]['amount'] = $groups[$item->employee_loan_id]['amount']->plus($item->amount);
        }

        return $groups;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{sss: string, pagibig: string, total: string}
     */
    private function sumTotals(array $rows): array
    {
        $sssRows = array_filter($rows, fn (array $row) => $row['agency'] === StatutoryTableVersion::AGENCY_SSS);
        $pagibigRows = array_filter($rows, fn (array $row) => $row['agency'] === StatutoryTableVersion::AGENCY_PAGIBIG);

        return [
            'sss' => AccountBalanceCalculator::formatAmount(PaymentAllocation::sumAmounts(array_column($sssRows, 'amount'))),
            'pagibig' => AccountBalanceCalculator::formatAmount(PaymentAllocation::sumAmounts(array_column($pagibigRows, 'amount'))),
            'total' => AccountBalanceCalculator::formatAmount(PaymentAllocation::sumAmounts(array_column($rows, 'amount'))),
        ];
    }
}
