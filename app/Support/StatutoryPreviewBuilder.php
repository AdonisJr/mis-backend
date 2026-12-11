<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;

class StatutoryPreviewBuilder
{
    public const FREQUENCIES = ['monthly', 'semi_monthly'];

    public const PERIODS_PER_MONTH = ['monthly' => 1, 'semi_monthly' => 2];

    /** @var array<string, string|int> */
    private array $sssPart = [];

    /** @var array<string, string|int> */
    private array $philHealthPart = [];

    /** @var array<string, string|int> */
    private array $pagIbigPart = [];

    /** @var array<string, string|int> */
    private array $withholdingPart = [];

    public function __construct(private readonly string $monthlySalary, private readonly CarbonInterface $payDate, private readonly string $frequency) {}

    /** @return array<string, mixed> */
    public function build(): array
    {
        $this->sssPart = $this->buildSssPart();
        $this->philHealthPart = $this->buildPhilHealthPart();
        $this->pagIbigPart = $this->buildPagIbigPart();
        $employeeShares = BigDecimal::of($this->sssPart['ee_total'])->plus($this->philHealthPart['ee_share'])->plus($this->pagIbigPart['ee_share']);
        $this->withholdingPart = $this->buildWithholdingPart($employeeShares);

        return [
            'monthly_basic_salary' => AssessmentCalculator::formatMoney(BigDecimal::of($this->monthlySalary)),
            'pay_date' => $this->payDate->toDateString(),
            'frequency' => $this->frequency,
            'sss' => $this->sssPart,
            'philhealth' => $this->philHealthPart,
            'pagibig' => $this->pagIbigPart,
            'withholding_tax' => $this->withholdingPart,
            'totals' => $this->buildTotals(),
        ];
    }

    /** @return array<string, string|int> */
    private function buildSssPart(): array
    {
        $calculator = SssCalculator::forPayDate($this->payDate);

        return ['version_id' => $calculator->getVersionId(), ...$calculator->calculate($this->monthlySalary)];
    }

    /** @return array<string, string|int> */
    private function buildPhilHealthPart(): array
    {
        $calculator = PhilHealthCalculator::forPayDate($this->payDate);

        return ['version_id' => $calculator->getVersionId(), ...$calculator->calculate($this->monthlySalary)];
    }

    /** @return array<string, string|int> */
    private function buildPagIbigPart(): array
    {
        $calculator = PagIbigCalculator::forPayDate($this->payDate);

        return ['version_id' => $calculator->getVersionId(), ...$calculator->calculate($this->monthlySalary)];
    }

    /** @return array<string, string|int> */
    private function buildWithholdingPart(BigDecimal $employeeShares): array
    {
        $calculator = WithholdingTaxCalculator::forPayDate($this->payDate);
        $monthlyTaxable = BigDecimal::of($this->monthlySalary)->minus($employeeShares);
        $periodTaxable = BigDecimal::max(
            $monthlyTaxable->dividedBy(self::PERIODS_PER_MONTH[$this->frequency], AssessmentCalculator::MONEY_SCALE, RoundingMode::HalfUp),
            BigDecimal::zero(),
        );
        $taxableCompensation = AssessmentCalculator::formatMoney($periodTaxable);

        return [
            'version_id' => $calculator->getVersionId(),
            'frequency' => $this->frequency,
            'taxable_compensation' => $taxableCompensation,
            'tax' => $calculator->calculateTax($taxableCompensation, $this->frequency),
        ];
    }

    /** @return array{ee_total: string, er_total: string} */
    private function buildTotals(): array
    {
        $employeeTotal = BigDecimal::of($this->sssPart['ee_total'])
            ->plus($this->philHealthPart['ee_share'])
            ->plus($this->pagIbigPart['ee_share'])
            ->plus($this->withholdingPart['tax']);
        $employerTotal = BigDecimal::of($this->sssPart['er_total'])->plus($this->philHealthPart['er_share'])->plus($this->pagIbigPart['er_share']);

        return [
            'ee_total' => AssessmentCalculator::formatMoney($employeeTotal),
            'er_total' => AssessmentCalculator::formatMoney($employerTotal),
        ];
    }
}
