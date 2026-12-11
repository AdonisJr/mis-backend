<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Source: HDMF Circular No. 460 (Pag-IBIG Fund contribution rates; maximum fund salary 10,000), published at https://www.pagibigfund.gov.ph.
    // VERIFIED: all values.
    // Literal values on purpose: this migration must insert the same rows even if model constants change later.
    private const AGENCY = 'pagibig';

    private const EFFECTIVE_FROM = '2024-02-01';

    private const SOURCE_CIRCULAR = 'HDMF Circular No. 460';

    private const ROWS = [
        ['low_salary_ceiling' => '1500.00', 'ee_low_rate_percent' => '1.00', 'ee_rate_percent' => '2.00', 'er_rate_percent' => '2.00', 'max_fund_salary' => '10000.00'],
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

        DB::table('pagibig_contribution_rates')->insert(array_map(fn (array $seedRow) => [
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

        DB::table('pagibig_contribution_rates')->where('statutory_table_version_id', $agencyVersions->first()->id)->delete();
        DB::table('statutory_table_versions')->where('id', $agencyVersions->first()->id)->delete();
    }
};
