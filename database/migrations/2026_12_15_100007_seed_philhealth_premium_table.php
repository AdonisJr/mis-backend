<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Source: PhilHealth Circular No. 2020-0005 and PhilHealth Advisory No. PA2025-0002 (5 % premium, income floor 10,000, ceiling 100,000), published at https://www.philhealth.gov.ph.
    // VERIFIED: the rate, floor and ceiling values.
    // UNVERIFIED (a human checks before merge): that no 2026 restatement replaces them.
    // Literal values on purpose: this migration must insert the same rows even if model constants change later.
    private const AGENCY = 'philhealth';

    private const EFFECTIVE_FROM = '2024-01-01';

    private const SOURCE_CIRCULAR = 'PhilHealth Circular No. 2020-0005; PhilHealth Advisory No. PA2025-0002';

    private const ROWS = [
        ['rate_percent' => '5.00', 'income_floor' => '10000.00', 'income_ceiling' => '100000.00'],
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

        DB::table('philhealth_premium_rates')->insert(array_map(fn (array $seedRow) => [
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

        DB::table('philhealth_premium_rates')->where('statutory_table_version_id', $agencyVersions->first()->id)->delete();
        DB::table('statutory_table_versions')->where('id', $agencyVersions->first()->id)->delete();
    }
};
