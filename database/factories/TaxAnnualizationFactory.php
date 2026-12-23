<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\StatutoryTableVersion;
use App\Models\TaxAnnualization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaxAnnualization>
 */
class TaxAnnualizationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'year' => fake()->unique()->numberBetween(2060, 2080),
            'payroll_run_id' => PayrollRun::factory()->approved(),
            'payroll_run_line_id' => fn (array $attributes) => PayrollRunLine::factory()->create([
                'payroll_run_id' => $attributes['payroll_run_id'],
                'employee_id' => $attributes['employee_id'],
            ])->id,
            'withholding_version_id' => fn () => StatutoryTableVersion::where('agency', StatutoryTableVersion::AGENCY_BIR_WITHHOLDING)->orderBy('id')->value('id'),
            'present_taxable_compensation' => '0.00',
            'present_tax_withheld' => '0.00',
            'previous_taxable_compensation' => '0.00',
            'previous_tax_withheld' => '0.00',
            'annual_taxable_compensation' => '0.00',
            'annual_tax_due' => '0.00',
            'total_tax_withheld' => '0.00',
            'additional_tax' => '0.00',
            'tax_refund' => '0.00',
        ];
    }
}
