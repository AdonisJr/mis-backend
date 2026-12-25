<?php

namespace App\Support;

use App\Models\BenefitPlanRate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** The monthly premium of one enrollment at one rate, and how the employee and the employer share it. */
class BenefitPremiumCalculator
{
    public function __construct(private readonly BenefitPlanRate $rate) {}

    /** @return array{monthly_premium: string, employee_share: string, employer_share: string} */
    public function calculate(int $dependentCount): array
    {
        $premium = BigDecimal::of($this->rate->member_premium)->plus(BigDecimal::of($this->rate->dependent_premium)->multipliedBy($dependentCount));
        $employerShare = $premium->multipliedBy($this->rate->employer_share_percent)->dividedBy(100, AssessmentCalculator::MONEY_SCALE, RoundingMode::HalfUp);

        // the employee side takes the centavo, so the two shares always total the premium
        return [
            'monthly_premium' => AssessmentCalculator::formatMoney($premium),
            'employee_share' => AssessmentCalculator::formatMoney($premium->minus($employerShare)),
            'employer_share' => AssessmentCalculator::formatMoney($employerShare),
        ];
    }
}
