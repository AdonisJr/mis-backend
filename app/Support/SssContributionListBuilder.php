<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\PayrollRunLine;
use App\Models\StatutoryTableVersion;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/** The SSS contribution list of a month: each employee's shares from the posted items, and the MSC the share was taken on. */
class SssContributionListBuilder
{
    private const SHARE_KEYS_BY_CODE = [
        PayrollContributionCalculator::CODE_SSS_EE => 'ee_share',
        PayrollContributionCalculator::CODE_SSS_MPF_EE => 'mpf_ee',
        PayrollContributionCalculator::CODE_SSS_ER => 'er_share',
        PayrollContributionCalculator::CODE_SSS_MPF_ER => 'mpf_er',
        PayrollContributionCalculator::CODE_SSS_EC => 'ec',
    ];

    private const TOTAL_KEYS = ['ee_share', 'mpf_ee', 'ee_total', 'er_share', 'mpf_er', 'ec', 'er_total', 'total'];

    private const VERSION_ATTRIBUTE = 'sss_version_id';

    private const BASE_FLAG = 'is_sss_base';

    /** @var Collection<int, StatutoryTableVersion>|null */
    private ?Collection $versions = null;

    /** @var array<int, SssCalculator> */
    private array $calculators = [];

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
        $shares = PayrollMonthSource::sumAmountsByCode($employeeLines, array_keys(self::SHARE_KEYS_BY_CODE));
        $eeShare = $shares[PayrollContributionCalculator::CODE_SSS_EE];
        $mpfEe = $shares[PayrollContributionCalculator::CODE_SSS_MPF_EE];
        $erShare = $shares[PayrollContributionCalculator::CODE_SSS_ER];
        $mpfEr = $shares[PayrollContributionCalculator::CODE_SSS_MPF_ER];
        $ec = $shares[PayrollContributionCalculator::CODE_SSS_EC];
        $eeTotal = $eeShare->plus($mpfEe);
        $erTotal = $erShare->plus($mpfEr)->plus($ec);

        return [
            'employee' => $employee->describeForFiling(),
            'sss_no' => $employee->sss_no,
            'msc' => $this->findMsc($employeeLines),
            'ee_share' => AccountBalanceCalculator::formatAmount($eeShare),
            'mpf_ee' => AccountBalanceCalculator::formatAmount($mpfEe),
            'ee_total' => AccountBalanceCalculator::formatAmount($eeTotal),
            'er_share' => AccountBalanceCalculator::formatAmount($erShare),
            'mpf_er' => AccountBalanceCalculator::formatAmount($mpfEr),
            'ec' => AccountBalanceCalculator::formatAmount($ec),
            'er_total' => AccountBalanceCalculator::formatAmount($erTotal),
            'total' => AccountBalanceCalculator::formatAmount($eeTotal->plus($erTotal)),
        ];
    }

    // the table version of the month's last line that took one, applied to the month's SSS base
    /** @param Collection<int, PayrollRunLine> $employeeLines */
    private function findMsc(Collection $employeeLines): string
    {
        $versionId = $employeeLines->whereNotNull(self::VERSION_ATTRIBUTE)->sortByDesc('id')->first()?->{self::VERSION_ATTRIBUTE};
        $base = PayrollMonthSource::sumFlaggedBase($employeeLines, self::BASE_FLAG);
        $calculator = $versionId === null ? null : $this->findCalculator((int) $versionId);

        if ($calculator === null || ! $base->isPositive()) {
            return AccountBalanceCalculator::formatAmount(BigDecimal::zero());
        }

        return AccountBalanceCalculator::formatAmount(BigDecimal::of($calculator->calculate((string) $base)['msc']));
    }

    private function findCalculator(int $versionId): ?SssCalculator
    {
        if (isset($this->calculators[$versionId])) {
            return $this->calculators[$versionId];
        }

        $version = $this->loadVersions()->get($versionId);

        return $version === null ? null : $this->calculators[$versionId] = new SssCalculator($version);
    }

    /** @return Collection<int, StatutoryTableVersion> one query for every version the month's lines name */
    private function loadVersions(): Collection
    {
        return $this->versions ??= StatutoryTableVersion::query()
            ->whereKey($this->source->loadLines()->pluck(self::VERSION_ATTRIBUTE)->filter()->unique()->values())
            ->get()
            ->keyBy('id');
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
