<?php

namespace Tests\Feature;

use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithGovernmentReports;
use Tests\TestCase;

class GovernmentMonthlyReportTest extends TestCase
{
    use InteractsWithGovernmentReports;
    use RefreshDatabase;

    private const SSS_KEYS = ['month', 'run_count', 'employer', 'employee_count', 'employees', 'totals', 'tie_out'];

    private const SSS_ROW_KEYS = ['employee', 'sss_no', 'msc', 'ee_share', 'mpf_ee', 'ee_total', 'er_share', 'mpf_er', 'ec', 'er_total', 'total'];

    private const LOAN_KEYS = ['month', 'run_count', 'agency', 'employer', 'employee_count', 'employees', 'totals', 'tie_out'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpGovernmentReports();
    }

    private function fetchMarch(string $url, string $extraQuery = ''): TestResponse
    {
        return $this->actAsHr()->getJson($url.self::MARCH_QUERY.$extraQuery);
    }

    public function test_the_sss_list_rederives_the_msc_and_sums_the_shares(): void
    {
        $this->createMarchFixture();

        $response = $this->fetchMarch(self::SSS_LIST_URL)->assertOk();

        $this->assertSame(self::SSS_KEYS, array_keys($response->json('sss_contribution_list')));
        $this->assertSame(self::SSS_ROW_KEYS, array_keys($response->json('sss_contribution_list.employees.0')));
        $this->assertSame(self::EMPLOYEE_BLOCK_KEYS, array_keys($response->json('sss_contribution_list.employees.0.employee')));
        $response->assertJsonPath('sss_contribution_list.month', '2091-03')->assertJsonPath('sss_contribution_list.run_count', 1)->assertJsonPath('sss_contribution_list.employee_count', 2);
        $rows = $response->json('sss_contribution_list.employees');
        $this->assertSame(['Alpha', '90-0000001-0', '26000.00', '1000.00', '300.00', '1300.00', '2000.00', '600.00', '30.00', '2630.00', '3930.00'], [$rows[0]['employee']['last_name'], ...array_slice(array_values($rows[0]), 1)]);
        $this->assertSame(['Bravo', '90-0000002-0', '12000.00', '600.00', '0.00', '600.00', '1200.00', '0.00', '10.00', '1210.00', '1810.00'], [$rows[1]['employee']['last_name'], ...array_slice(array_values($rows[1]), 1)]);
        $response->assertJsonPath('sss_contribution_list.totals', [
            'ee_share' => '1600.00', 'mpf_ee' => '300.00', 'ee_total' => '1900.00', 'er_share' => '3200.00', 'mpf_er' => '600.00', 'ec' => '40.00', 'er_total' => '3840.00', 'total' => '5740.00',
        ]);
    }

    public function test_the_philhealth_list_uses_the_premium_base(): void
    {
        $this->createMarchFixture();

        $rows = $this->fetchMarch(self::PHILHEALTH_URL)->assertOk()->assertJsonPath('philhealth_remittance.totals', ['ee_share' => '952.50', 'er_share' => '952.50', 'total' => '1905.00'])->json('philhealth_remittance.employees');

        $this->assertSame(['employee', 'philhealth_no', 'basic_salary', 'ee_share', 'er_share', 'total'], array_keys($rows[0]));
        $this->assertSame(['90-000000001-0', '26100.00', '652.50', '652.50', '1305.00'], array_slice(array_values($rows[0]), 1));
        $this->assertSame(['90-000000002-0', '12000.00', '300.00', '300.00', '600.00'], array_slice(array_values($rows[1]), 1));
    }

    public function test_the_pagibig_list_holds_contributions_only(): void
    {
        $this->createMarchFixture();

        $response = $this->fetchMarch(self::PAGIBIG_URL)->assertOk()->assertJsonPath('pagibig_contributions.totals', ['ee_share' => '400.00', 'er_share' => '400.00', 'total' => '800.00']);

        $rows = $response->json('pagibig_contributions.employees');
        $this->assertSame(['employee', 'pagibig_mid', 'monthly_compensation', 'ee_share', 'er_share', 'total'], array_keys($rows[0]));
        $this->assertSame(['9000-0000-0001', '26100.00', '200.00', '200.00', '400.00'], array_slice(array_values($rows[0]), 1));
        $this->assertSame(['9000-0000-0002', '12000.00', '200.00', '200.00', '400.00'], array_slice(array_values($rows[1]), 1));
    }

    public function test_the_loan_remittance_lists_sss_and_pagibig_loans_and_filters_by_agency(): void
    {
        $this->createMarchFixture();

        $response = $this->fetchMarch(self::LOAN_URL)->assertOk();

        $this->assertSame(self::LOAN_KEYS, array_keys($response->json('loan_remittance')));
        $rows = $response->json('loan_remittance.employees');
        $this->assertSame(['employee', 'agency', 'agency_number', 'loan', 'amount'], array_keys($rows[0]));
        $this->assertSame(['id', 'principal', 'start_date', 'balance'], array_keys($rows[0]['loan']));
        $this->assertSame(['sss', '90-0000001-0', '1000.00', '9000.00'], [$rows[0]['agency'], $rows[0]['agency_number'], $rows[0]['amount'], $rows[0]['loan']['balance']]);
        $this->assertSame(['pagibig', '9000-0000-0002', '500.00', '9500.00'], [$rows[1]['agency'], $rows[1]['agency_number'], $rows[1]['amount'], $rows[1]['loan']['balance']]);
        $response->assertJsonPath('loan_remittance.agency', null)->assertJsonPath('loan_remittance.employee_count', 2)
            ->assertJsonPath('loan_remittance.totals', ['sss' => '1000.00', 'pagibig' => '500.00', 'total' => '1500.00']);

        $sssOnly = $this->fetchMarch(self::LOAN_URL, '&agency=sss')->assertOk();

        $this->assertCount(1, $sssOnly->json('loan_remittance.employees'));
        $sssOnly->assertJsonPath('loan_remittance.agency', 'sss')->assertJsonPath('loan_remittance.employee_count', 1)
            ->assertJsonPath('loan_remittance.totals', ['sss' => '1000.00', 'pagibig' => '0.00', 'total' => '1000.00']);
    }

    public function test_unposted_cancelled_and_other_month_runs_are_left_out(): void
    {
        $this->createMarchFixture();
        $marchFields = ['month_start' => '2091-03-01', 'pay_date' => '2091-03-31'];

        foreach ([PayrollRun::factory(), PayrollRun::factory()->computed(), PayrollRun::factory()->approved(), PayrollRun::factory()->cancelled()] as $unpostedFactory) {
            $this->addMarkerLine($unpostedFactory->create($marchFields));
        }

        $this->addMarkerLine(PayrollRun::factory()->posted()->create(['month_start' => '2091-04-01', 'pay_date' => '2091-04-30']));

        $response = $this->fetchMarch(self::SSS_LIST_URL)->assertOk();

        $response->assertJsonPath('sss_contribution_list.run_count', 1)->assertJsonPath('sss_contribution_list.employee_count', 2)->assertJsonPath('sss_contribution_list.totals.ee_share', '1600.00');
        $this->assertSame('0.00', $response->json('sss_contribution_list.tie_out.0.difference'));

        $this->addMarkerLine(PayrollRun::factory()->paid()->create($marchFields));

        $this->fetchMarch(self::SSS_LIST_URL)->assertOk()
            ->assertJsonPath('sss_contribution_list.run_count', 2)->assertJsonPath('sss_contribution_list.employee_count', 3)->assertJsonPath('sss_contribution_list.totals.ee_share', '2377.00');
    }

    public function test_a_month_with_no_posted_run_gives_empty_rows_and_zero_totals(): void
    {
        $this->createMarchFixture();
        $emptyMonth = '?year=2091&month=5';

        foreach ([self::SSS_LIST_URL, self::PHILHEALTH_URL, self::PAGIBIG_URL, self::LOAN_URL] as $url) {
            $report = current($this->actAsHr()->getJson($url.$emptyMonth)->assertOk()->json());

            $this->assertSame([], $report['employees'], $url);
            $this->assertSame([0, 0], [$report['run_count'], $report['employee_count']], $url);
            $this->assertSame(['0.00'], array_values(array_unique($report['totals'])), $url);
            $this->assertSame([['0.00', '0.00', '0.00', true]], array_values(array_unique(array_map(fn (array $row) => [$row['report_total'], $row['ledger_total'], $row['difference'], $row['is_mapped']], $report['tie_out']), SORT_REGULAR)), $url);
        }
    }

    public function test_an_employee_with_zero_shares_gets_a_zero_row(): void
    {
        $run = PayrollRun::factory()->posted()->create(['month_start' => '2091-03-01', 'pay_date' => '2091-03-31']);
        PayrollRunLine::factory()->create(['payroll_run_id' => $run->id]);

        $row = $this->fetchMarch(self::SSS_LIST_URL)->assertOk()->assertJsonPath('sss_contribution_list.employee_count', 1)->json('sss_contribution_list.employees.0');

        $this->assertSame(['0.00'], array_values(array_unique(array_slice(array_values($row), 2))));
        $this->assertNull($row['sss_no']);
    }

    public function test_the_monthly_reports_validate_year_month_and_agency(): void
    {
        $invalidCases = [
            'missing year' => ['?month=3', 'year'], 'missing month' => ['?year=2091', 'month'], 'month 0' => ['?year=2091&month=0', 'month'],
            'month 13' => ['?year=2091&month=13', 'month'], 'year 1999' => ['?year=1999&month=3', 'year'], 'year 2100' => ['?year=2100&month=3', 'year'],
            'month abc' => ['?year=2091&month=abc', 'month'],
        ];

        foreach ($this->listMonthlyUrls() as $url) {
            foreach ($invalidCases as $caseName => [$query, $errorKey]) {
                $this->actAsHr()->getJson($url.$query)->assertUnprocessable()->assertJsonValidationErrors($errorKey);
            }

            $this->actAsHr()->getJson($url.'?year=2091&month=3')->assertOk();
        }

        $this->fetchMarch(self::LOAN_URL, '&agency=bir')->assertUnprocessable()->assertJsonValidationErrors('agency');
    }

    // a line with one SSS_EE item of a new employee: it only counts when its run is posted in March 2091
    private function addMarkerLine(PayrollRun $run): void
    {
        $this->addShare(PayrollRunLine::factory()->create(['payroll_run_id' => $run->id]), 'SSS_EE', '777.00');
    }
}
