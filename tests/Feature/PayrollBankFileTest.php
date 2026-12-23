<?php

namespace Tests\Feature;

use App\Models\EmployeeAuditLog;
use App\Models\PayrollRun;
use App\Models\PostingMapping;
use App\Support\PayrollBankFileBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithPayrollPosting;
use Tests\TestCase;

class PayrollBankFileTest extends TestCase
{
    use InteractsWithPayrollPosting;
    use RefreshDatabase;

    private const HEADER_LINE = "Account number,Account name,Amount\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    // two bank employees and one paid in cash, all with a full first fortnight
    private function createMixedPostedRun(): PayrollRun
    {
        $this->createBankEmployee('2222222222', ['last_name' => 'Bravo', 'first_name' => 'Ben']);
        $this->createBankEmployee('1111111111', ['last_name' => 'Alpha', 'first_name' => 'Ann']);
        $this->createFullFortnightEmployee(['payment_method' => 'cash', 'last_name' => 'Charlie', 'first_name' => 'Cy']);

        return $this->createPostedRun();
    }

    private function downloadBankFile(PayrollRun $run): TestResponse
    {
        return $this->actAsHr()->get(sprintf(self::BANK_FILE_URL_FORMAT, $run->id));
    }

    public function test_the_file_lists_the_bank_lines_by_name_and_leaves_cash_out(): void
    {
        $run = $this->createMixedPostedRun();

        $response = $this->downloadBankFile($run)->assertOk();

        $this->assertSame(self::HEADER_LINE."1111111111,\"Alpha, Ann\",14312.55\n2222222222,\"Bravo, Ben\",14312.55\n", $response->getContent());
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $response->assertHeader('Content-Disposition', 'attachment; filename="PR-000001-bank-file.csv"');
    }

    public function test_the_payment_method_is_frozen_at_approval(): void
    {
        $run = $this->createMixedPostedRun();
        $methods = $run->lines()->orderBy('id')->pluck('payment_method')->all();
        $run->lines()->first()->employee->forceFill(['payment_method' => 'cash'])->save();

        $this->assertSame(['bank', 'bank', 'cash'], $methods);
        $this->assertStringContainsString('Bravo, Ben', $this->downloadBankFile($run)->assertOk()->getContent());
        $this->assertSame(['bank', 'bank', 'cash'], $run->lines()->orderBy('id')->pluck('payment_method')->all());
    }

    public function test_every_exported_employee_gets_one_audit_row_with_the_field_name_only(): void
    {
        $run = $this->createMixedPostedRun();

        $this->downloadBankFile($run)->assertOk();

        $auditRows = EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_BANK_FILE_EXPORT)->get();
        $this->assertCount(2, $auditRows);
        $this->assertSame([['bank_account_no'], ['bank_account_no']], $auditRows->pluck('changed_fields')->all());
        $this->assertSame([$this->findPreparer()->id], $auditRows->pluck('actor_user_id')->unique()->values()->all());
        $this->assertStringNotContainsString('1111111111', $auditRows->toJson());
    }

    public function test_c9_an_employee_without_an_account_number_refuses_the_export_and_writes_no_audit_row(): void
    {
        $run = $this->createMixedPostedRun();
        $run->lines()->where('payment_method', 'bank')->get()->each(fn ($line) => $line->employee->forceFill(['bank_account_no' => null])->save());

        $this->downloadBankFile($run)->assertUnprocessable()
            ->assertJsonPath('errors.run.0', sprintf(PayrollBankFileBuilder::MISSING_ACCOUNT_MESSAGE_FORMAT, 2));

        $this->assertSame(0, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_BANK_FILE_EXPORT)->count());
    }

    public function test_c12_a_run_with_no_bank_line_of_positive_net_pay_has_no_file(): void
    {
        $employee = $this->createIndebtedEmployee();
        $employee->forceFill(['payment_method' => 'bank', 'bank_account_no' => '3333333333'])->save();
        $run = $this->createPostedRun($employee->id);

        $this->downloadBankFile($run)->assertUnprocessable()->assertJsonPath('errors.run.0', PayrollBankFileBuilder::NO_BANK_LINES_MESSAGE);
        $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id)->assertOk()->assertJsonPath('payroll_run.can_download_bank_file', false);
    }

    public function test_a_computed_or_approved_run_has_no_file(): void
    {
        $this->createBankEmployee('1111111111');
        $run = $this->createComputedRun();

        $this->downloadBankFile($run)->assertUnprocessable()->assertJsonPath('errors.status.0', PayrollBankFileBuilder::NOT_POSTED_MESSAGE);

        $this->unmapPurpose(PostingMapping::PURPOSE_SALARIES_PAYABLE);
        $this->approveViaApi($run)->assertOk()->assertJsonPath('payroll_run.status', 'approved');

        $this->downloadBankFile($run)->assertUnprocessable()->assertJsonPath('errors.status.0', PayrollBankFileBuilder::NOT_POSTED_MESSAGE);
        $this->assertSame(0, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_BANK_FILE_EXPORT)->count());
    }

    public function test_c8_a_name_that_starts_like_a_formula_is_neutralised(): void
    {
        $this->createBankEmployee('1111111111', ['last_name' => '=SUM(A1)', 'first_name' => 'Ann']);
        $run = $this->createPostedRun();

        $this->assertSame(self::HEADER_LINE."1111111111,\"'=SUM(A1), Ann\",14312.55\n", $this->downloadBankFile($run)->assertOk()->getContent());
    }

    public function test_the_file_is_the_same_after_the_payment_is_recorded(): void
    {
        $run = $this->createMixedPostedRun();
        $fileBefore = $this->downloadBankFile($run)->assertOk()->getContent();

        $this->recordRunPayment($run)->assertCreated();

        $this->assertSame($fileBefore, $this->downloadBankFile($run)->assertOk()->getContent());
    }
}
