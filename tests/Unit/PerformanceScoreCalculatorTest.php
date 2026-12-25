<?php

namespace Tests\Unit;

use App\Support\PerformanceScoreCalculator;
use PHPUnit\Framework\TestCase;

class PerformanceScoreCalculatorTest extends TestCase
{
    private const FIXTURE_PATH = __DIR__.'/../Fixtures/performance-score.json';

    /** @return array<string, mixed> */
    private function loadFixture(): array
    {
        return json_decode(file_get_contents(self::FIXTURE_PATH), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_every_fixture_score_case_matches_the_overall_score(): void
    {
        $fixture = $this->loadFixture();
        $calculator = new PerformanceScoreCalculator($fixture['scale_labels']);

        foreach ($fixture['score_cases'] as $scoreCase) {
            $this->assertSame($scoreCase['overall_score'], $calculator->computeOverallScore($scoreCase['criteria']), $scoreCase['name']);
            $this->assertSame($scoreCase['rating_label'], $calculator->findRatingLabel($scoreCase['overall_score']), $scoreCase['name']);
        }
    }

    public function test_every_fixture_band_case_matches_the_rating_label(): void
    {
        $fixture = $this->loadFixture();
        $calculator = new PerformanceScoreCalculator($fixture['scale_labels']);

        $this->assertSame($fixture['band_floors'], PerformanceScoreCalculator::BAND_FLOORS);

        foreach ($fixture['band_cases'] as $bandCase) {
            $this->assertSame($bandCase['rating_label'], $calculator->findRatingLabel($bandCase['overall_score']), $bandCase['overall_score']);
        }
    }

    public function test_the_half_up_case_rounds_1_885_to_1_89(): void
    {
        $calculator = new PerformanceScoreCalculator($this->loadFixture()['scale_labels']);

        $this->assertSame('1.89', $calculator->computeOverallScore([['weight' => '11.50', 'score' => 1], ['weight' => '88.50', 'score' => 2]]));
    }

    public function test_the_labels_come_from_the_constructor_scale(): void
    {
        $calculator = new PerformanceScoreCalculator(['E', 'D', 'C', 'B', 'A']);

        $this->assertSame('E', $calculator->findRatingLabel('1.00'));
        $this->assertSame('C', $calculator->findRatingLabel('2.50'));
        $this->assertSame('A', $calculator->findRatingLabel('5.00'));
    }
}
