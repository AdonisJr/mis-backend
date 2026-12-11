<?php

namespace App\Support;

use App\Models\PagIbigContributionRate;
use App\Models\StatutoryTableVersion;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;

class PagIbigCalculator
{
    public function __construct(private readonly StatutoryTableVersion $version) {}

    public static function forPayDate(CarbonInterface $payDate): ?self
    {
        $version = StatutoryTableVersion::findInForce(StatutoryTableVersion::AGENCY_PAGIBIG, $payDate);

        return $version === null ? null : new self($version);
    }

    public function getVersionId(): int
    {
        return $this->version->id;
    }

    /** @return array{basis: string, ee_share: string, er_share: string} */
    public function calculate(string $monthlySalary): array
    {
        /** @var PagIbigContributionRate $rate */
        $rate = $this->version->listRows()->first();
        $salary = BigDecimal::of($monthlySalary)->toScale(AssessmentCalculator::MONEY_SCALE, RoundingMode::HalfUp);
        $basis = BigDecimal::min($salary, $rate->max_fund_salary);
        $eeRatePercent = $salary->isLessThanOrEqualTo($rate->low_salary_ceiling) ? $rate->ee_low_rate_percent : $rate->ee_rate_percent;

        return [
            'basis' => AssessmentCalculator::formatMoney($basis),
            'ee_share' => AssessmentCalculator::formatMoney(AssessmentCalculator::calculatePercent($basis, $eeRatePercent)),
            'er_share' => AssessmentCalculator::formatMoney(AssessmentCalculator::calculatePercent($basis, $rate->er_rate_percent)),
        ];
    }
}
