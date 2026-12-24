<?php

namespace Tests\Feature;

use App\Models\EmployeeLoan;
use App\Models\PayItemType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithGovernmentReports;
use Tests\TestCase;

class GovernmentReportTieOutTest extends TestCase
{
    use InteractsWithGovernmentReports;
    use RefreshDatabase;

    private const REPORT_KEYS = [
        self::SSS_LIST_URL => 'sss_contribution_list', self::PHILHEALTH_URL => 'philhealth_remittance', self::PAGIBIG_URL => 'pagibig_contributions',
        self::LOAN_URL => 'loan_remittance', self::BIR_1601C_URL => 'bir_1601c',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpGovernmentReports();
    }

    /** @return list<array<string, mixed>> */
    private function fetchTieOut(string $url, string $query = self::MARCH_QUERY): array
    {
        return $this->fetchReport($url, $query)->json(self::REPORT_KEYS[$url].'.tie_out');
    }

    private function fetchReport(string $url, string $query = self::MARCH_QUERY): TestResponse
    {
        return $this->actAsHr()->getJson($url.$query)->assertOk();
    }

    /** @param  array<string, mixed>  $row */
    private function readFigures(array $row): array
    {
        return [$row['key'], $row['report_total'], $row['ledger_total'], $row['difference']];
    }

    public function test_the_month_totals_tie_to_2110_2100_and_2120(): void
    {
        $this->createMarchFixture();

        $tieOut = $this->fetchTieOut(self::SSS_LIST_URL);

        $this->assertSame(self::TIE_OUT_ROW_KEYS, array_keys($tieOut[0]));
        $this->assertSame(['contributions', '8445.00', '8445.00', '0.00'], $this->readFigures($tieOut[0]));
        $this->assertSame(['withholding_tax', '1500.00', '1500.00', '0.00'], $this->readFigures($tieOut[1]));
        $this->assertSame(['loans', '1500.00', '1500.00', '0.00'], $this->readFigures($tieOut[2]));
        $this->assertSame([[['code' => '2110', 'name' => $tieOut[0]['accounts'][0]['name']]], [['code' => '2100', 'name' => $tieOut[1]['accounts'][0]['name']]], [['code' => '2120', 'name' => $tieOut[2]['accounts'][0]['name']]]], array_column($tieOut, 'accounts'));
        $this->assertSame([true, true, true], array_column($tieOut, 'is_mapped'));

        foreach (array_keys(self::REPORT_KEYS) as $url) {
            $this->assertSame($tieOut, $this->fetchTieOut($url), $url);
        }
    }

    public function test_a_company_loan_on_2120_shows_a_difference(): void
    {
        $companyType = PayItemType::factory()->deduction()->create(['code' => 'COMPANY_LOAN', 'account_id' => $this->findAccountId('2120')]);
        $companyLoan = EmployeeLoan::factory()->create(['pay_item_type_id' => $companyType->id]);
        $companyItem = [
            'kind' => 'deduction', 'source' => 'loan', 'code' => 'COMPANY_LOAN', 'pay_item_type_id' => $companyType->id, 'employee_loan_id' => $companyLoan->id,
            'account_code' => '2120', 'taxable' => 'no', 'amount' => '250.00',
        ];
        $this->createMarchFixture([$companyItem]);

        $response = $this->fetchReport(self::LOAN_URL);

        $this->assertSame(['loans', '1500.00', '1750.00', '-250.00'], $this->readFigures($response->json('loan_remittance.tie_out.2')));
        $response->assertJsonPath('loan_remittance.totals.total', '1500.00');
        $this->assertCount(2, $response->json('loan_remittance.employees'));
    }

    public function test_an_unmapped_purpose_shows_not_mapped(): void
    {
        $this->createMarchFixture();
        $this->unmapPurpose('contributions_payable');

        $tieOut = $this->fetchTieOut(self::PHILHEALTH_URL);

        $this->assertSame(['contributions', '8445.00', null, null], $this->readFigures($tieOut[0]));
        $this->assertSame([[], false], [$tieOut[0]['accounts'], $tieOut[0]['is_mapped']]);
        $this->assertSame(['withholding_tax', '1500.00', '1500.00', '0.00'], $this->readFigures($tieOut[1]));
    }

    public function test_a_zero_month_ties_at_zero(): void
    {
        $this->createMarchFixture();

        $tieOut = $this->fetchTieOut(self::SSS_LIST_URL, '?year=2091&month=7');

        foreach ($tieOut as $row) {
            $this->assertSame([$row['key'], '0.00', '0.00', '0.00', true], [...$this->readFigures($row), $row['is_mapped']]);
        }
    }

    public function test_a_deferred_loan_ties_on_the_posted_amount(): void
    {
        $this->createMarchFixture([], ['amount' => '600.00', 'deferred_amount' => '400.00']);

        $response = $this->fetchReport(self::LOAN_URL);

        $this->assertSame('600.00', $response->json('loan_remittance.employees.0.amount'));
        $response->assertJsonPath('loan_remittance.totals', ['sss' => '600.00', 'pagibig' => '500.00', 'total' => '1100.00']);
        $this->assertSame(['loans', '1100.00', '1100.00', '0.00'], $this->readFigures($response->json('loan_remittance.tie_out.2')));
    }
}
