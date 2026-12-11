<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Source: BIR Revenue Regulations No. 11-2018, Annex E, withholding tax table effective 2023-01-01, published at https://www.bir.gov.ph.
    // VERIFIED: monthly row 2 (20833.01 to 33332.99, base tax 0.00, 15 %, excess over 20833.00).
    // UNVERIFIED (a human checks every other row against the official PDF before merge): all daily, weekly, semi-monthly, annual rows and the remaining monthly rows.
    // Literal values on purpose: this migration must insert the same rows even if model constants change later.
    private const AGENCY = 'bir_withholding';

    private const EFFECTIVE_FROM = '2023-01-01';

    private const SOURCE_CIRCULAR = 'BIR Revenue Regulations No. 11-2018, Annex E (effective 2023-01-01)';

    private const ROWS = [
        ['frequency' => 'daily', 'range_from' => '0.00', 'range_to' => '685.00', 'base_tax' => '0.00', 'rate_percent' => '0.00', 'excess_over' => '0.00'],
        ['frequency' => 'daily', 'range_from' => '685.01', 'range_to' => '1095.99', 'base_tax' => '0.00', 'rate_percent' => '15.00', 'excess_over' => '685.00'],
        ['frequency' => 'daily', 'range_from' => '1096.00', 'range_to' => '2191.99', 'base_tax' => '61.65', 'rate_percent' => '20.00', 'excess_over' => '1096.00'],
        ['frequency' => 'daily', 'range_from' => '2192.00', 'range_to' => '5478.99', 'base_tax' => '280.85', 'rate_percent' => '25.00', 'excess_over' => '2192.00'],
        ['frequency' => 'daily', 'range_from' => '5479.00', 'range_to' => '21917.99', 'base_tax' => '1102.60', 'rate_percent' => '30.00', 'excess_over' => '5479.00'],
        ['frequency' => 'daily', 'range_from' => '21918.00', 'range_to' => null, 'base_tax' => '6034.30', 'rate_percent' => '35.00', 'excess_over' => '21918.00'],
        ['frequency' => 'weekly', 'range_from' => '0.00', 'range_to' => '4808.00', 'base_tax' => '0.00', 'rate_percent' => '0.00', 'excess_over' => '0.00'],
        ['frequency' => 'weekly', 'range_from' => '4808.01', 'range_to' => '7691.99', 'base_tax' => '0.00', 'rate_percent' => '15.00', 'excess_over' => '4808.00'],
        ['frequency' => 'weekly', 'range_from' => '7692.00', 'range_to' => '15384.99', 'base_tax' => '432.60', 'rate_percent' => '20.00', 'excess_over' => '7692.00'],
        ['frequency' => 'weekly', 'range_from' => '15385.00', 'range_to' => '38461.99', 'base_tax' => '1971.20', 'rate_percent' => '25.00', 'excess_over' => '15385.00'],
        ['frequency' => 'weekly', 'range_from' => '38462.00', 'range_to' => '153845.99', 'base_tax' => '7740.45', 'rate_percent' => '30.00', 'excess_over' => '38462.00'],
        ['frequency' => 'weekly', 'range_from' => '153846.00', 'range_to' => null, 'base_tax' => '42355.65', 'rate_percent' => '35.00', 'excess_over' => '153846.00'],
        ['frequency' => 'semi_monthly', 'range_from' => '0.00', 'range_to' => '10417.00', 'base_tax' => '0.00', 'rate_percent' => '0.00', 'excess_over' => '0.00'],
        ['frequency' => 'semi_monthly', 'range_from' => '10417.01', 'range_to' => '16666.99', 'base_tax' => '0.00', 'rate_percent' => '15.00', 'excess_over' => '10417.00'],
        ['frequency' => 'semi_monthly', 'range_from' => '16667.00', 'range_to' => '33332.99', 'base_tax' => '937.50', 'rate_percent' => '20.00', 'excess_over' => '16667.00'],
        ['frequency' => 'semi_monthly', 'range_from' => '33333.00', 'range_to' => '83332.99', 'base_tax' => '4270.70', 'rate_percent' => '25.00', 'excess_over' => '33333.00'],
        ['frequency' => 'semi_monthly', 'range_from' => '83333.00', 'range_to' => '333332.99', 'base_tax' => '16770.70', 'rate_percent' => '30.00', 'excess_over' => '83333.00'],
        ['frequency' => 'semi_monthly', 'range_from' => '333333.00', 'range_to' => null, 'base_tax' => '91770.70', 'rate_percent' => '35.00', 'excess_over' => '333333.00'],
        ['frequency' => 'monthly', 'range_from' => '0.00', 'range_to' => '20833.00', 'base_tax' => '0.00', 'rate_percent' => '0.00', 'excess_over' => '0.00'],
        ['frequency' => 'monthly', 'range_from' => '20833.01', 'range_to' => '33332.99', 'base_tax' => '0.00', 'rate_percent' => '15.00', 'excess_over' => '20833.00'],
        ['frequency' => 'monthly', 'range_from' => '33333.00', 'range_to' => '66666.99', 'base_tax' => '1875.00', 'rate_percent' => '20.00', 'excess_over' => '33333.00'],
        ['frequency' => 'monthly', 'range_from' => '66667.00', 'range_to' => '166666.99', 'base_tax' => '8541.80', 'rate_percent' => '25.00', 'excess_over' => '66667.00'],
        ['frequency' => 'monthly', 'range_from' => '166667.00', 'range_to' => '666666.99', 'base_tax' => '33541.80', 'rate_percent' => '30.00', 'excess_over' => '166667.00'],
        ['frequency' => 'monthly', 'range_from' => '666667.00', 'range_to' => null, 'base_tax' => '183541.80', 'rate_percent' => '35.00', 'excess_over' => '666667.00'],
        ['frequency' => 'annual', 'range_from' => '0.00', 'range_to' => '250000.00', 'base_tax' => '0.00', 'rate_percent' => '0.00', 'excess_over' => '0.00'],
        ['frequency' => 'annual', 'range_from' => '250000.01', 'range_to' => '400000.00', 'base_tax' => '0.00', 'rate_percent' => '15.00', 'excess_over' => '250000.00'],
        ['frequency' => 'annual', 'range_from' => '400000.01', 'range_to' => '800000.00', 'base_tax' => '22500.00', 'rate_percent' => '20.00', 'excess_over' => '400000.00'],
        ['frequency' => 'annual', 'range_from' => '800000.01', 'range_to' => '2000000.00', 'base_tax' => '102500.00', 'rate_percent' => '25.00', 'excess_over' => '800000.00'],
        ['frequency' => 'annual', 'range_from' => '2000000.01', 'range_to' => '8000000.00', 'base_tax' => '402500.00', 'rate_percent' => '30.00', 'excess_over' => '2000000.00'],
        ['frequency' => 'annual', 'range_from' => '8000000.01', 'range_to' => null, 'base_tax' => '2202500.00', 'rate_percent' => '35.00', 'excess_over' => '8000000.00'],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::table('statutory_table_versions')->where('agency', self::AGENCY)->exists()) {
            return;
        }

        $seededAt = now();
        $versionId = DB::table('statutory_table_versions')->insertGetId([
            'agency' => self::AGENCY,
            'effective_from' => self::EFFECTIVE_FROM,
            'effective_to' => null,
            'status' => 'active',
            'source_circular' => self::SOURCE_CIRCULAR,
            'activated_at' => $seededAt,
            'created_at' => $seededAt,
            'updated_at' => $seededAt,
        ]);

        DB::table('withholding_tax_brackets')->insert(array_map(fn (array $seedRow) => [
            ...$seedRow,
            'statutory_table_version_id' => $versionId,
            'created_at' => $seededAt,
            'updated_at' => $seededAt,
        ], self::ROWS));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $agencyVersions = DB::table('statutory_table_versions')->where('agency', self::AGENCY)->get();

        // HR may have added more versions since the seed, and those must survive a rollback
        if ($agencyVersions->count() !== 1 || $agencyVersions->first()->source_circular !== self::SOURCE_CIRCULAR) {
            return;
        }

        DB::table('withholding_tax_brackets')->where('statutory_table_version_id', $agencyVersions->first()->id)->delete();
        DB::table('statutory_table_versions')->where('id', $agencyVersions->first()->id)->delete();
    }
};
