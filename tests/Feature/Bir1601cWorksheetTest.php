<?php

namespace Tests\Feature;

use App\Models\EmployeeAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithGovernmentReports;
use Tests\TestCase;

class Bir1601cWorksheetTest extends TestCase
{
    use InteractsWithGovernmentReports;
    use RefreshDatabase;

    private const WORKSHEET_KEYS = ['month', 'run_count', 'employer', 'employee_count', 'compensation', 'tax_withheld', 'adjustments', 'tax_to_remit', 'tie_out'];

    private const COMPENSATION_KEYS = [
        'gross_compensation', 'mwe_basic', 'mwe_premiums', 'thirteenth_month_and_other_benefits', 'de_minimis',
        'employee_shares', 'other_non_taxable', 'total_non_taxable', 'taxable_compensation',
    ];

    private const REFUND_ITEM = ['code' => 'TAX_REFUND', 'amount' => '300.00', 'account_code' => '2100', 'taxable' => 'no'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpGovernmentReports();
    }

    private function fetchWorksheet(): TestResponse
    {
        return $this->actAsHr()->getJson(self::BIR_1601C_URL.self::MARCH_QUERY)->assertOk();
    }

    public function test_the_worksheet_splits_compensation_into_non_taxable_parts(): void
    {
        $this->createMarchFixture();

        $response = $this->fetchWorksheet();

        $this->assertSame(self::WORKSHEET_KEYS, array_keys($response->json('bir_1601c')));
        $this->assertSame(self::COMPENSATION_KEYS, array_keys($response->json('bir_1601c.compensation')));
        $this->assertArrayNotHasKey('employees', $response->json('bir_1601c'));
        $response->assertJsonPath('bir_1601c.compensation', [
            'gross_compensation' => '40100.00', 'mwe_basic' => '12000.00', 'mwe_premiums' => '500.00', 'thirteenth_month_and_other_benefits' => '0.00', 'de_minimis' => '1500.00',
            'employee_shares' => '2152.50', 'other_non_taxable' => '0.00', 'total_non_taxable' => '16152.50', 'taxable_compensation' => '23947.50',
        ])->assertJsonPath('bir_1601c.tax_withheld', '1500.00')
            ->assertJsonPath('bir_1601c.adjustments', '0.00')
            ->assertJsonPath('bir_1601c.tax_to_remit', '1500.00')
            ->assertJsonPath('bir_1601c.employee_count', 2)
            ->assertJsonPath('bir_1601c.month', '2091-03');
    }

    public function test_a_tax_refund_is_the_months_adjustment(): void
    {
        $this->createMarchFixture([self::REFUND_ITEM]);

        $response = $this->fetchWorksheet();

        $response->assertJsonPath('bir_1601c.adjustments', '-300.00')
            ->assertJsonPath('bir_1601c.tax_withheld', '1500.00')
            ->assertJsonPath('bir_1601c.tax_to_remit', '1200.00')
            ->assertJsonPath('bir_1601c.compensation.gross_compensation', '40100.00')
            ->assertJsonPath('bir_1601c.compensation.taxable_compensation', '23947.50');
        $this->assertSame(['withholding_tax', '1200.00', '1200.00', '0.00'], [
            $response->json('bir_1601c.tie_out.1.key'), $response->json('bir_1601c.tie_out.1.report_total'), $response->json('bir_1601c.tie_out.1.ledger_total'), $response->json('bir_1601c.tie_out.1.difference'),
        ]);
    }

    public function test_the_worksheet_writes_no_audit_row(): void
    {
        $this->createMarchFixture();

        $this->fetchWorksheet();

        $this->assertSame(0, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_GOVERNMENT_REPORT)->count());
    }
}
