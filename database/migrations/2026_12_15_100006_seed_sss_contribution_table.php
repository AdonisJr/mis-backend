<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Source: SSS Circular No. 2024-006 (15 % contribution rate, EE 5 % / ER 10 %, MSC 5,000 to 35,000, MPF above 20,000), schedule published at https://www.sss.gov.ph.
    // VERIFIED: the 15 % rate split, the MSC range and the MPF threshold.
    // UNVERIFIED (a human checks these against the official PDF before merge): the 500-peso bracket edges and the EC 10 / 30 threshold.
    // Literal values on purpose: this migration must insert the same rows even if model constants change later.
    private const AGENCY = 'sss';

    private const EFFECTIVE_FROM = '2025-01-01';

    private const SOURCE_CIRCULAR = 'SSS Circular No. 2024-006';

    private const ROWS = [
        ['range_from' => '0.00', 'range_to' => '5249.99', 'msc' => '5000.00', 'ee_share' => '250.00', 'er_share' => '500.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '5250.00', 'range_to' => '5749.99', 'msc' => '5500.00', 'ee_share' => '275.00', 'er_share' => '550.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '5750.00', 'range_to' => '6249.99', 'msc' => '6000.00', 'ee_share' => '300.00', 'er_share' => '600.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '6250.00', 'range_to' => '6749.99', 'msc' => '6500.00', 'ee_share' => '325.00', 'er_share' => '650.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '6750.00', 'range_to' => '7249.99', 'msc' => '7000.00', 'ee_share' => '350.00', 'er_share' => '700.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '7250.00', 'range_to' => '7749.99', 'msc' => '7500.00', 'ee_share' => '375.00', 'er_share' => '750.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '7750.00', 'range_to' => '8249.99', 'msc' => '8000.00', 'ee_share' => '400.00', 'er_share' => '800.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '8250.00', 'range_to' => '8749.99', 'msc' => '8500.00', 'ee_share' => '425.00', 'er_share' => '850.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '8750.00', 'range_to' => '9249.99', 'msc' => '9000.00', 'ee_share' => '450.00', 'er_share' => '900.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '9250.00', 'range_to' => '9749.99', 'msc' => '9500.00', 'ee_share' => '475.00', 'er_share' => '950.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '9750.00', 'range_to' => '10249.99', 'msc' => '10000.00', 'ee_share' => '500.00', 'er_share' => '1000.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '10250.00', 'range_to' => '10749.99', 'msc' => '10500.00', 'ee_share' => '525.00', 'er_share' => '1050.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '10750.00', 'range_to' => '11249.99', 'msc' => '11000.00', 'ee_share' => '550.00', 'er_share' => '1100.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '11250.00', 'range_to' => '11749.99', 'msc' => '11500.00', 'ee_share' => '575.00', 'er_share' => '1150.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '11750.00', 'range_to' => '12249.99', 'msc' => '12000.00', 'ee_share' => '600.00', 'er_share' => '1200.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '12250.00', 'range_to' => '12749.99', 'msc' => '12500.00', 'ee_share' => '625.00', 'er_share' => '1250.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '12750.00', 'range_to' => '13249.99', 'msc' => '13000.00', 'ee_share' => '650.00', 'er_share' => '1300.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '13250.00', 'range_to' => '13749.99', 'msc' => '13500.00', 'ee_share' => '675.00', 'er_share' => '1350.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '13750.00', 'range_to' => '14249.99', 'msc' => '14000.00', 'ee_share' => '700.00', 'er_share' => '1400.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '14250.00', 'range_to' => '14749.99', 'msc' => '14500.00', 'ee_share' => '725.00', 'er_share' => '1450.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '14750.00', 'range_to' => '15249.99', 'msc' => '15000.00', 'ee_share' => '750.00', 'er_share' => '1500.00', 'ec' => '30.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '15250.00', 'range_to' => '15749.99', 'msc' => '15500.00', 'ee_share' => '775.00', 'er_share' => '1550.00', 'ec' => '30.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '15750.00', 'range_to' => '16249.99', 'msc' => '16000.00', 'ee_share' => '800.00', 'er_share' => '1600.00', 'ec' => '30.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '16250.00', 'range_to' => '16749.99', 'msc' => '16500.00', 'ee_share' => '825.00', 'er_share' => '1650.00', 'ec' => '30.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '16750.00', 'range_to' => '17249.99', 'msc' => '17000.00', 'ee_share' => '850.00', 'er_share' => '1700.00', 'ec' => '30.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '17250.00', 'range_to' => '17749.99', 'msc' => '17500.00', 'ee_share' => '875.00', 'er_share' => '1750.00', 'ec' => '30.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '17750.00', 'range_to' => '18249.99', 'msc' => '18000.00', 'ee_share' => '900.00', 'er_share' => '1800.00', 'ec' => '30.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '18250.00', 'range_to' => '18749.99', 'msc' => '18500.00', 'ee_share' => '925.00', 'er_share' => '1850.00', 'ec' => '30.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '18750.00', 'range_to' => '19249.99', 'msc' => '19000.00', 'ee_share' => '950.00', 'er_share' => '1900.00', 'ec' => '30.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '19250.00', 'range_to' => '19749.99', 'msc' => '19500.00', 'ee_share' => '975.00', 'er_share' => '1950.00', 'ec' => '30.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '19750.00', 'range_to' => '20249.99', 'msc' => '20000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
        ['range_from' => '20250.00', 'range_to' => '20749.99', 'msc' => '20500.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '25.00', 'mpf_er' => '50.00'],
        ['range_from' => '20750.00', 'range_to' => '21249.99', 'msc' => '21000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '50.00', 'mpf_er' => '100.00'],
        ['range_from' => '21250.00', 'range_to' => '21749.99', 'msc' => '21500.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '75.00', 'mpf_er' => '150.00'],
        ['range_from' => '21750.00', 'range_to' => '22249.99', 'msc' => '22000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '100.00', 'mpf_er' => '200.00'],
        ['range_from' => '22250.00', 'range_to' => '22749.99', 'msc' => '22500.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '125.00', 'mpf_er' => '250.00'],
        ['range_from' => '22750.00', 'range_to' => '23249.99', 'msc' => '23000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '150.00', 'mpf_er' => '300.00'],
        ['range_from' => '23250.00', 'range_to' => '23749.99', 'msc' => '23500.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '175.00', 'mpf_er' => '350.00'],
        ['range_from' => '23750.00', 'range_to' => '24249.99', 'msc' => '24000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '200.00', 'mpf_er' => '400.00'],
        ['range_from' => '24250.00', 'range_to' => '24749.99', 'msc' => '24500.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '225.00', 'mpf_er' => '450.00'],
        ['range_from' => '24750.00', 'range_to' => '25249.99', 'msc' => '25000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '250.00', 'mpf_er' => '500.00'],
        ['range_from' => '25250.00', 'range_to' => '25749.99', 'msc' => '25500.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '275.00', 'mpf_er' => '550.00'],
        ['range_from' => '25750.00', 'range_to' => '26249.99', 'msc' => '26000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '300.00', 'mpf_er' => '600.00'],
        ['range_from' => '26250.00', 'range_to' => '26749.99', 'msc' => '26500.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '325.00', 'mpf_er' => '650.00'],
        ['range_from' => '26750.00', 'range_to' => '27249.99', 'msc' => '27000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '350.00', 'mpf_er' => '700.00'],
        ['range_from' => '27250.00', 'range_to' => '27749.99', 'msc' => '27500.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '375.00', 'mpf_er' => '750.00'],
        ['range_from' => '27750.00', 'range_to' => '28249.99', 'msc' => '28000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '400.00', 'mpf_er' => '800.00'],
        ['range_from' => '28250.00', 'range_to' => '28749.99', 'msc' => '28500.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '425.00', 'mpf_er' => '850.00'],
        ['range_from' => '28750.00', 'range_to' => '29249.99', 'msc' => '29000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '450.00', 'mpf_er' => '900.00'],
        ['range_from' => '29250.00', 'range_to' => '29749.99', 'msc' => '29500.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '475.00', 'mpf_er' => '950.00'],
        ['range_from' => '29750.00', 'range_to' => '30249.99', 'msc' => '30000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '500.00', 'mpf_er' => '1000.00'],
        ['range_from' => '30250.00', 'range_to' => '30749.99', 'msc' => '30500.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '525.00', 'mpf_er' => '1050.00'],
        ['range_from' => '30750.00', 'range_to' => '31249.99', 'msc' => '31000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '550.00', 'mpf_er' => '1100.00'],
        ['range_from' => '31250.00', 'range_to' => '31749.99', 'msc' => '31500.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '575.00', 'mpf_er' => '1150.00'],
        ['range_from' => '31750.00', 'range_to' => '32249.99', 'msc' => '32000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '600.00', 'mpf_er' => '1200.00'],
        ['range_from' => '32250.00', 'range_to' => '32749.99', 'msc' => '32500.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '625.00', 'mpf_er' => '1250.00'],
        ['range_from' => '32750.00', 'range_to' => '33249.99', 'msc' => '33000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '650.00', 'mpf_er' => '1300.00'],
        ['range_from' => '33250.00', 'range_to' => '33749.99', 'msc' => '33500.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '675.00', 'mpf_er' => '1350.00'],
        ['range_from' => '33750.00', 'range_to' => '34249.99', 'msc' => '34000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '700.00', 'mpf_er' => '1400.00'],
        ['range_from' => '34250.00', 'range_to' => '34749.99', 'msc' => '34500.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '725.00', 'mpf_er' => '1450.00'],
        ['range_from' => '34750.00', 'range_to' => null, 'msc' => '35000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '750.00', 'mpf_er' => '1500.00'],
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

        DB::table('sss_contribution_brackets')->insert(array_map(fn (array $seedRow) => [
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

        DB::table('sss_contribution_brackets')->where('statutory_table_version_id', $agencyVersions->first()->id)->delete();
        DB::table('statutory_table_versions')->where('id', $agencyVersions->first()->id)->delete();
    }
};
