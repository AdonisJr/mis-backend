<?php

namespace App\Support;

use App\Models\StatutoryTableVersion;
use App\Models\WithholdingTaxBracket;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use InvalidArgumentException;

class WithholdingTaxCalculator
{
    public const UNKNOWN_FREQUENCY_MESSAGE = 'Unknown pay frequency: %s';

    public function __construct(private readonly StatutoryTableVersion $version) {}

    public static function forPayDate(CarbonInterface $payDate): ?self
    {
        $version = StatutoryTableVersion::findInForce(StatutoryTableVersion::AGENCY_BIR_WITHHOLDING, $payDate);

        return $version === null ? null : new self($version);
    }

    public function getVersionId(): int
    {
        return $this->version->id;
    }

    public function calculateTax(string $taxableAmount, string $frequency): string
    {
        if (! in_array($frequency, WithholdingTaxBracket::FREQUENCIES, true)) {
            throw new InvalidArgumentException(sprintf(self::UNKNOWN_FREQUENCY_MESSAGE, $frequency));
        }

        $amount = BigDecimal::of($taxableAmount)->toScale(AssessmentCalculator::MONEY_SCALE, RoundingMode::HalfUp);
        $bracket = $amount->isPositive() ? $this->findBracket($amount, $frequency) : null;

        if ($bracket === null) {
            return AssessmentCalculator::formatMoney(BigDecimal::zero());
        }

        $excessTax = AssessmentCalculator::calculatePercent($amount->minus($bracket->excess_over), $bracket->rate_percent);

        return AssessmentCalculator::formatMoney($excessTax->plus($bracket->base_tax));
    }

    private function findBracket(BigDecimal $amount, string $frequency): ?WithholdingTaxBracket
    {
        return $this->version->listRows()->first(fn (WithholdingTaxBracket $bracket) => $bracket->frequency === $frequency
            && $amount->isGreaterThanOrEqualTo($bracket->range_from)
            && ($bracket->range_to === null || $amount->isLessThanOrEqualTo($bracket->range_to)));
    }
}
