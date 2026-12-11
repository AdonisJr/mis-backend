<?php

namespace App\Support;

use App\Models\SssContributionBracket;
use App\Models\StatutoryTableVersion;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;

class SssCalculator
{
    public function __construct(private readonly StatutoryTableVersion $version) {}

    public static function forPayDate(CarbonInterface $payDate): ?self
    {
        $version = StatutoryTableVersion::findInForce(StatutoryTableVersion::AGENCY_SSS, $payDate);

        return $version === null ? null : new self($version);
    }

    public function getVersionId(): int
    {
        return $this->version->id;
    }

    /** @return array{msc: string, ee_share: string, er_share: string, ec: string, mpf_ee: string, mpf_er: string, ee_total: string, er_total: string} */
    public function calculate(string $monthlySalary): array
    {
        $salary = BigDecimal::of($monthlySalary)->toScale(AssessmentCalculator::MONEY_SCALE, RoundingMode::HalfUp);
        $bracket = $this->findBracket($salary);
        $eeTotal = BigDecimal::of($bracket->ee_share)->plus($bracket->mpf_ee);
        $erTotal = BigDecimal::of($bracket->er_share)->plus($bracket->mpf_er)->plus($bracket->ec);

        return [
            'msc' => $bracket->msc,
            'ee_share' => $bracket->ee_share,
            'er_share' => $bracket->er_share,
            'ec' => $bracket->ec,
            'mpf_ee' => $bracket->mpf_ee,
            'mpf_er' => $bracket->mpf_er,
            'ee_total' => AssessmentCalculator::formatMoney($eeTotal),
            'er_total' => AssessmentCalculator::formatMoney($erTotal),
        ];
    }

    private function findBracket(BigDecimal $salary): SssContributionBracket
    {
        $brackets = $this->version->listRows();
        $matchedBracket = $brackets->first(fn (SssContributionBracket $bracket) => $salary->isGreaterThanOrEqualTo($bracket->range_from)
            && ($bracket->range_to === null || $salary->isLessThanOrEqualTo($bracket->range_to)));

        return $matchedBracket ?? $brackets->first();
    }
}
