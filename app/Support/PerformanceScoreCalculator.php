<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

class PerformanceScoreCalculator
{
    // lowest overall score that earns each higher label; the bands are half-open
    public const BAND_FLOORS = ['1.50', '2.50', '3.50', '4.50'];

    public const WEIGHT_DIVISOR = 100;

    public const SCORE_SCALE = 2;

    /** @param list<string> $scaleLabels index 0 is the label of the lowest band */
    public function __construct(private readonly array $scaleLabels) {}

    /**
     * @param  list<array{weight: string, score: int}>  $weightedScores
     */
    public function computeOverallScore(array $weightedScores): string
    {
        $weightedTotal = BigDecimal::zero();

        foreach ($weightedScores as $weightedScore) {
            $weightedTotal = $weightedTotal->plus(BigDecimal::of($weightedScore['weight'])->multipliedBy($weightedScore['score']));
        }

        return (string) $weightedTotal->dividedBy(self::WEIGHT_DIVISOR, self::SCORE_SCALE, RoundingMode::HalfUp)->toScale(self::SCORE_SCALE);
    }

    public function findRatingLabel(string $overallScore): string
    {
        $overall = BigDecimal::of($overallScore);
        $bandIndex = 0;

        foreach (self::BAND_FLOORS as $bandFloor) {
            $bandIndex += $overall->isGreaterThanOrEqualTo($bandFloor) ? 1 : 0;
        }

        return $this->scaleLabels[$bandIndex];
    }
}
