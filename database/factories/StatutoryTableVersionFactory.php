<?php

namespace Database\Factories;

use App\Models\PagIbigContributionRate;
use App\Models\PhilHealthPremiumRate;
use App\Models\SssContributionBracket;
use App\Models\StatutoryTableVersion;
use App\Models\WithholdingTaxBracket;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StatutoryTableVersion>
 */
class StatutoryTableVersionFactory extends Factory
{
    // bounded years after every fixed test date (tests use 2027-2031)
    private const FACTORY_YEAR_MIN = 2090;

    private const FACTORY_YEAR_MAX = 2099;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $factoryYear = fake()->unique()->numberBetween(self::FACTORY_YEAR_MIN, self::FACTORY_YEAR_MAX);

        return [
            'agency' => StatutoryTableVersion::AGENCY_SSS,
            'effective_from' => $factoryYear.'-01-01',
            'effective_to' => $factoryYear.'-12-31',
            'status' => StatutoryTableVersion::STATUS_DRAFT,
            'source_circular' => 'Factory Circular '.fake()->unique()->numerify('###'),
        ];
    }

    public function active(): static
    {
        return $this->state(fn (array $attributes) => ['status' => StatutoryTableVersion::STATUS_ACTIVE, 'activated_at' => now()]);
    }

    public function forAgency(string $agency): static
    {
        return $this->state(fn (array $attributes) => ['agency' => $agency]);
    }

    public function withRows(): static
    {
        return $this->afterCreating(function (StatutoryTableVersion $version) {
            match ($version->agency) {
                StatutoryTableVersion::AGENCY_SSS => SssContributionBracket::factory()->for($version, 'version')->create(),
                StatutoryTableVersion::AGENCY_PHILHEALTH => PhilHealthPremiumRate::factory()->for($version, 'version')->create(),
                StatutoryTableVersion::AGENCY_PAGIBIG => PagIbigContributionRate::factory()->for($version, 'version')->create(),
                default => $this->createWithholdingRows($version),
            };
        });
    }

    private function createWithholdingRows(StatutoryTableVersion $version): void
    {
        foreach (WithholdingTaxBracket::FREQUENCIES as $frequency) {
            WithholdingTaxBracket::factory()->for($version, 'version')->create(['frequency' => $frequency]);
        }
    }
}
