<?php

namespace Tests\Feature\Concerns;

use App\Models\StatutoryTableVersion;
use Illuminate\Testing\TestResponse;

trait InteractsWithStatutoryTables
{
    use InteractsWithHr;

    private const STATUTORY_TABLES_URL = '/api/mis/hr/statutory-tables';

    private const PREVIEW_URL = self::STATUTORY_TABLES_URL.'/preview';

    private const TIMINGS_URL = '/api/mis/hr/contribution-timings';

    private const TEST_CIRCULAR = 'Test Circular 2027-01';

    private const TEST_FROM = '2027-01-01';

    private const TEST_TO = '2027-12-31';

    private const TEST_NEXT_FROM = '2028-01-01';

    private const UNKNOWN_ID = 999999;

    private const VERSION_KEYS = ['id', 'agency', 'effective_from', 'effective_to', 'status', 'source_circular', 'is_active', 'is_editable', 'activated_at', 'created_at', 'updated_at'];

    private const DETAIL_KEYS = [...self::VERSION_KEYS, 'rows'];

    private const AGENCY_ROW_KEYS = [
        'sss' => ['range_from', 'range_to', 'msc', 'ee_share', 'er_share', 'ec', 'mpf_ee', 'mpf_er'],
        'philhealth' => ['rate_percent', 'income_floor', 'income_ceiling'],
        'pagibig' => ['low_salary_ceiling', 'ee_low_rate_percent', 'ee_rate_percent', 'er_rate_percent', 'max_fund_salary'],
        'bir_withholding' => ['frequency', 'range_from', 'range_to', 'base_tax', 'rate_percent', 'excess_over'],
    ];

    private const TIMING_KEYS = ['contribution', 'timing', 'updated_at'];

    private ?string $statutoryAdminToken = null;

    private function resolveStatutoryToken(): string
    {
        return $this->statutoryAdminToken ??= $this->createHrAdminToken();
    }

    private function findSeededVersion(string $agency): StatutoryTableVersion
    {
        return StatutoryTableVersion::where('agency', $agency)->orderBy('id')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function copySeededVersion(string $agency, array $overrides = []): TestResponse
    {
        return $this->withToken($this->resolveStatutoryToken())->postJson(self::STATUTORY_TABLES_URL, [
            'copy_from_version_id' => $this->findSeededVersion($agency)->id,
            'effective_from' => self::TEST_FROM,
            'effective_to' => self::TEST_TO,
            'source_circular' => self::TEST_CIRCULAR,
            ...$overrides,
        ]);
    }

    private function activateVersionById(int $versionId): TestResponse
    {
        return $this->withToken($this->resolveStatutoryToken())->putJson(self::STATUTORY_TABLES_URL.'/'.$versionId.'/activate');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildUpdatePayload(string $agency, array $overrides = []): array
    {
        return [
            'effective_from' => self::TEST_FROM,
            'effective_to' => self::TEST_TO,
            'source_circular' => 'Updated Circular',
            'rows' => $this->buildRowsPayload($agency),
            ...$overrides,
        ];
    }

    /**
     * @return list<array<string, string|null>>
     */
    private function buildRowsPayload(string $agency): array
    {
        return match ($agency) {
            'sss' => $this->buildSssRowsPayload(),
            'philhealth' => [['rate_percent' => '5.00', 'income_floor' => '10000.00', 'income_ceiling' => '100000.00']],
            'pagibig' => [['low_salary_ceiling' => '1500.00', 'ee_low_rate_percent' => '1.00', 'ee_rate_percent' => '2.00', 'er_rate_percent' => '2.00', 'max_fund_salary' => '10000.00']],
            default => array_map(
                fn (string $frequency) => ['frequency' => $frequency, 'range_from' => '0.00', 'range_to' => null, 'base_tax' => '0.00', 'rate_percent' => '0.00', 'excess_over' => '0.00'],
                ['daily', 'weekly', 'semi_monthly', 'monthly', 'annual'],
            ),
        };
    }

    /**
     * @return list<array<string, string|null>>
     */
    private function buildSssRowsPayload(): array
    {
        return [
            ['range_from' => '0.00', 'range_to' => '9999.99', 'msc' => '5000.00', 'ee_share' => '250.00', 'er_share' => '500.00', 'ec' => '10.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
            ['range_from' => '10000.00', 'range_to' => '19999.99', 'msc' => '15000.00', 'ee_share' => '750.00', 'er_share' => '1500.00', 'ec' => '30.00', 'mpf_ee' => '0.00', 'mpf_er' => '0.00'],
            ['range_from' => '20000.00', 'range_to' => null, 'msc' => '35000.00', 'ee_share' => '1000.00', 'er_share' => '2000.00', 'ec' => '30.00', 'mpf_ee' => '750.00', 'mpf_er' => '1500.00'],
        ];
    }
}
