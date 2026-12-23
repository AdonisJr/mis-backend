<?php

namespace Tests\Feature;

use App\Models\DisbursementVoucher;
use App\Models\DisbursementVoucherLine;
use App\Models\EmployeeLoan;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use App\Models\StatutoryTableVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithPayrollPosting;
use Tests\TestCase;

class RemittanceDueTest extends TestCase
{
    use InteractsWithPayrollPosting;
    use RefreshDatabase;

    private const DUE_KEYS = ['month', 'run_count', 'rows', 'totals'];

    private const DUE_ROW_KEYS = ['agency', 'label', 'owed', 'paid', 'due'];

    private const AGENCIES = ['sss', 'philhealth', 'pagibig', 'bir', 'loans'];

    private const MARCH = '2091-03';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    // one run with one line holding an item per agency: SSS 611.11 + 222.22, PhilHealth 123.45 + 234.56, Pag-IBIG 345.67 + 456.78, tax 567.89, loan 678.90
    private function createMarchRun(string $status = PayrollRun::STATUS_POSTED, string $monthStart = '2091-03-01'): PayrollRun
    {
        $run = PayrollRun::factory()->create(['status' => $status, 'month_start' => $monthStart, 'pay_date' => $monthStart]);
        $line = PayrollRunLine::factory()->create(['payroll_run_id' => $run->id]);
        $loan = EmployeeLoan::factory()->create(['employee_id' => $line->employee_id, 'amortization' => '678.90']);
        $itemSpecs = [
            ['employee_share', '611.11', 'sss'], ['employer_share', '222.22', 'sss'],
            ['employee_share', '123.45', 'philhealth'], ['employer_share', '234.56', 'philhealth'],
            ['employee_share', '345.67', 'pagibig'], ['employer_share', '456.78', 'pagibig'],
        ];

        foreach ($itemSpecs as [$kind, $amount, $agency]) {
            PayrollRunItem::factory()->create(['payroll_run_line_id' => $line->id, 'kind' => $kind, 'amount' => $amount, 'statutory_table_version_id' => $this->findVersionId($agency)]);
        }

        PayrollRunItem::factory()->create(['payroll_run_line_id' => $line->id, 'kind' => 'tax', 'amount' => '567.89']);
        PayrollRunItem::factory()->loan($loan)->create(['payroll_run_line_id' => $line->id]);

        return $run;
    }

    private function findVersionId(string $agency): int
    {
        return StatutoryTableVersion::where('agency', $agency)->value('id') ?? StatutoryTableVersion::factory()->forAgency($agency)->create()->id;
    }

    private function createTaggedVoucher(string $agency, string $month, string $amount, string $voucherState = 'released'): DisbursementVoucher
    {
        $voucher = DisbursementVoucher::factory()->{$voucherState}()->create();
        DisbursementVoucherLine::factory()->remittance($agency, $month)->create(['disbursement_voucher_id' => $voucher->id, 'amount' => $amount]);

        return $voucher;
    }

    private function fetchDue(string $query = 'year=2091&month=3'): TestResponse
    {
        return $this->actAsHr()->getJson(self::REMITTANCE_DUE_URL.'?'.$query);
    }

    /** @return array<string, array<string, string>> the rows by agency */
    private function readRows(TestResponse $response): array
    {
        return collect($response->assertOk()->json('remittance_due.rows'))->keyBy('agency')->all();
    }

    public function test_the_owed_amounts_come_from_the_posted_runs_of_the_month(): void
    {
        $this->createMarchRun();

        $response = $this->fetchDue()->assertOk();

        $this->assertSame(self::DUE_KEYS, array_keys($response->json('remittance_due')));
        $this->assertSame(self::AGENCIES, array_column($response->json('remittance_due.rows'), 'agency'));
        $this->assertSame(['SSS', 'PhilHealth', 'Pag-IBIG', 'BIR withholding tax', 'SSS and Pag-IBIG loans'], array_column($response->json('remittance_due.rows'), 'label'));
        $this->assertSame(['sss' => '833.33', 'philhealth' => '358.01', 'pagibig' => '802.45', 'bir' => '567.89', 'loans' => '678.90'], array_map(fn (array $row) => $row['owed'], $this->readRows($response)));
        $response->assertJsonPath('remittance_due.month', self::MARCH)
            ->assertJsonPath('remittance_due.run_count', 1)
            ->assertJsonPath('remittance_due.totals', ['owed' => '3240.58', 'paid' => '0.00', 'due' => '3240.58']);
        $this->assertSame(self::DUE_ROW_KEYS, array_keys($response->json('remittance_due.rows.0')));
    }

    public function test_released_tagged_vouchers_net_what_is_owed_with_totals(): void
    {
        $this->createMarchRun();
        $this->createTaggedVoucher('sss', self::MARCH, '500.00');
        $this->createTaggedVoucher('sss', self::MARCH, '100.00');
        $this->createTaggedVoucher('bir', self::MARCH, '567.89');

        $response = $this->fetchDue();

        $rows = $this->readRows($response);
        $this->assertSame(['833.33', '600.00', '233.33'], [$rows['sss']['owed'], $rows['sss']['paid'], $rows['sss']['due']]);
        $this->assertSame(['0.00', '0.00'], [$rows['bir']['due'], $rows['philhealth']['paid']]);
        $response->assertJsonPath('remittance_due.totals', ['owed' => '3240.58', 'paid' => '1167.89', 'due' => '2072.69']);
    }

    public function test_c11_a_draft_voided_untagged_or_other_month_voucher_is_not_counted_as_paid(): void
    {
        $this->createMarchRun();
        $this->createTaggedVoucher('sss', self::MARCH, '111.00', 'approved');
        $this->createTaggedVoucher('sss', self::MARCH, '222.00', 'voided');
        $this->createTaggedVoucher('sss', '2091-04', '333.00');
        $untaggedVoucher = DisbursementVoucher::factory()->released()->create();
        DisbursementVoucherLine::factory()->create(['disbursement_voucher_id' => $untaggedVoucher->id, 'amount' => '444.00']);
        $draftVoucher = DisbursementVoucher::factory()->create();
        DisbursementVoucherLine::factory()->remittance('sss', self::MARCH)->create(['disbursement_voucher_id' => $draftVoucher->id, 'amount' => '555.00']);

        $this->assertSame('0.00', $this->readRows($this->fetchDue())['sss']['paid']);
    }

    public function test_unposted_runs_and_other_months_are_ignored(): void
    {
        $this->createMarchRun(PayrollRun::STATUS_APPROVED);
        $this->createMarchRun(PayrollRun::STATUS_COMPUTED);
        $this->createMarchRun(PayrollRun::STATUS_CANCELLED);
        $this->createMarchRun(PayrollRun::STATUS_POSTED, '2091-04-01');
        $this->createMarchRun(PayrollRun::STATUS_PAID);

        $response = $this->fetchDue()->assertOk()->assertJsonPath('remittance_due.run_count', 1);

        $this->assertSame('833.33', $this->readRows($response)['sss']['owed']);
    }

    public function test_a_refund_and_an_overpayment_show_a_negative_due(): void
    {
        $run = PayrollRun::factory()->posted()->create(['month_start' => '2091-03-01', 'pay_date' => '2091-03-15']);
        $line = PayrollRunLine::factory()->create(['payroll_run_id' => $run->id]);
        PayrollRunItem::factory()->create(['payroll_run_line_id' => $line->id, 'kind' => 'employee_share', 'amount' => '-72.50', 'statutory_table_version_id' => $this->findVersionId('philhealth')]);
        PayrollRunItem::factory()->create(['payroll_run_line_id' => $line->id, 'kind' => 'tax', 'amount' => '100.00']);
        $this->createTaggedVoucher('bir', self::MARCH, '250.00');

        $rows = $this->readRows($this->fetchDue());

        $this->assertSame(['-72.50', '0.00', '-72.50'], [$rows['philhealth']['owed'], $rows['philhealth']['paid'], $rows['philhealth']['due']]);
        $this->assertSame(['100.00', '250.00', '-150.00'], [$rows['bir']['owed'], $rows['bir']['paid'], $rows['bir']['due']]);
    }

    public function test_an_empty_month_has_five_zero_rows(): void
    {
        $response = $this->fetchDue('year=2091&month=5')->assertOk();

        $this->assertSame(self::DUE_KEYS, array_keys($response->json('remittance_due')));
        $this->assertCount(5, $response->json('remittance_due.rows'));

        foreach ($response->json('remittance_due.rows') as $row) {
            $this->assertSame(self::DUE_ROW_KEYS, array_keys($row));
            $this->assertSame(['0.00', '0.00', '0.00'], [$row['owed'], $row['paid'], $row['due']]);
        }

        $response->assertJsonPath('remittance_due.run_count', 0)->assertJsonPath('remittance_due.totals', ['owed' => '0.00', 'paid' => '0.00', 'due' => '0.00']);
    }

    public function test_the_year_and_month_are_validated(): void
    {
        $invalidCases = ['missing year' => ['month=3', 'year'], 'missing month' => ['year=2091', 'month'], 'month 13' => ['year=2091&month=13', 'month'], 'year 1999' => ['year=1999&month=3', 'year']];

        foreach ($invalidCases as $caseName => [$query, $errorKey]) {
            $this->fetchDue($query)->assertUnprocessable()->assertJsonValidationErrors($errorKey);
        }
    }

    public function test_only_admin_accountant_and_hr_can_read_it(): void
    {
        $this->getJson(self::REMITTANCE_DUE_URL.'?year=2091&month=3')->assertUnauthorized();

        foreach (['registrar', 'cashier', 'teacher', 'studentAccount', 'parentAccount'] as $roleState) {
            $this->actAsUser(User::factory()->{$roleState}()->create())->getJson(self::REMITTANCE_DUE_URL.'?year=2091&month=3')->assertForbidden();
        }

        foreach (['admin', 'accountant', 'hr'] as $roleState) {
            $this->actAsUser(User::factory()->{$roleState}()->create())->getJson(self::REMITTANCE_DUE_URL.'?year=2091&month=3')->assertOk();
        }
    }
}
