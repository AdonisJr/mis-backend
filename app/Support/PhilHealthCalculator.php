<?php

namespace App\Support;

use App\Models\PhilHealthPremiumRate;
use App\Models\StatutoryTableVersion;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;

class PhilHealthCalculator
{
    private const SHARE_DIVISOR = 2;

    public function __construct(private readonly StatutoryTableVersion $version) {}

    public static function forPayDate(CarbonInterface $payDate): ?self
    {
        $version = StatutoryTableVersion::findInForce(StatutoryTableVersion::AGENCY_PHILHEALTH, $payDate);

        return $version === null ? null : new self($version);
    }

    public function getVersionId(): int
    {
        return $this->version->id;
    }

    /** @return array{basis: string, premium: string, ee_share: string, er_share: string} */
    public function calculate(string $monthlySalary): array
    {
        /** @var PhilHealthPremiumRate $rate */
        $rate = $this->version->listRows()->first();
        $salary = BigDecimal::of($monthlySalary)->toScale(AssessmentCalculator::MONEY_SCALE, RoundingMode::HalfUp);
        $basis = BigDecimal::max(BigDecimal::min($salary, $rate->income_ceiling), $rate->income_floor);
        $premium = AssessmentCalculator::calculatePercent($basis, $rate->rate_percent);
        $eeShare = $premium->dividedBy(self::SHARE_DIVISOR, AssessmentCalculator::MONEY_SCALE, RoundingMode::HalfUp);

        return [
            'basis' => AssessmentCalculator::formatMoney($basis),
            'premium' => AssessmentCalculator::formatMoney($premium),
            'ee_share' => AssessmentCalculator::formatMoney($eeShare),
            'er_share' => AssessmentCalculator::formatMoney($premium->minus($eeShare)),
        ];
    }
}
