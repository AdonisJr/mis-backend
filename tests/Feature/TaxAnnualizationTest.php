<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\PreviousEmployerIncome;
use App\Models\TaxAnnualization;
use App\Support\PayrollRunApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Feature\Concerns\InteractsWithYearEndPayroll;
use Tests\TestCase;

class TaxAnnualizationTest extends TestCase
{
    use InteractsWithYearEndPayroll;
    use RefreshDatabase;

    private const RESULT_KEYS = [
        'id', 'employee', 'year', 'present_taxable_compensation', 'present_tax_withheld', 'previous_taxable_compensation', 'previous_tax_withheld',
        'annual_taxable_compensation', 'annual_tax_due', 'total_tax_withheld', 'additional_tax', 'tax_refund', 'payroll_run', 'created_at', 'updated_at',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    // locked lines of the year, one per month, each with the taxable pay and tax withheld given
    private function createWithheldYear(Employee $employee, int $lineCount, array $figures): void
    {
        foreach (range(1, $lineCount) as $month) {
            $this->createLockedYearLine($employee, [
                'pay_date' => sprintf('2091-%02d-28', $month),
                'taxable_pay' => $figures['taxable'],
                'withholding_tax' => $figures['withheld'],
            ]);
        }
    }

    private function createPreviousIncome(Employee $employee, string $taxable, string $withheld): void
    {
        PreviousEmployerIncome::factory()->create(['employee_id' => $employee->id, 'year' => self::YEAR, 'taxable_compensation' => $taxable, 'tax_withheld' => $withheld]);
    }

    // example 22: a refund of 4500.00
    private function createRefundEmployee(): Employee
    {
        $employee = $this->createYearEndEmployee();
        $this->createWithheldYear($employee, 6, ['taxable' => '30000.00', 'withheld' => '1500.00']);
        $this->createPreviousIncome($employee, '150000.00', '7500.00');

        return $employee;
    }

    private function computeAnnualizationRun(Employee $employee): int
    {
        $runId = $this->createAnnualizationRun([$employee->id])->assertCreated()->json('payroll_run.id');
        $this->computeViaApi($runId)->assertOk();

        return $runId;
    }

    public function test_example_22_previous_employer_income_gives_a_refund(): void
    {
        $employee = $this->createRefundEmployee();

        $runId = $this->computeAnnualizationRun($employee);

        $line = $this->findLine(PayrollRun::findOrFail($runId), $employee);
        $this->assertSame(['TAX_REFUND' => '4500.00'], $this->listItemAmounts($line));
        $this->assertSame(['4500.00', '4500.00', '0.00', '0.00'], [$line->gross_pay, $line->net_pay, $line->withholding_tax, $line->taxable_pay]);
        $this->approveRunViaApi($runId)->assertOk();
        $result = TaxAnnualization::sole();
        $this->assertSame(['330000.00', '12000.00', '16500.00', '0.00', '4500.00'], [
            $result->annual_taxable_compensation, $result->annual_tax_due, $result->total_tax_withheld, $result->additional_tax, $result->tax_refund,
        ]);
        $secondRunId = $this->computeAnnualizationRun($employee);
        $secondLine = $this->findLine(PayrollRun::findOrFail($secondRunId), $employee);
        $this->assertCount(0, $secondLine->items);
        $this->assertSame('0.00', $secondLine->gross_pay);
    }

    public function test_example_23_additional_tax_is_withheld_and_blocks_a_payless_line(): void
    {
        $employee = $this->createYearEndEmployee();
        $this->createWithheldYear($employee, 10, ['taxable' => '40000.00', 'withheld' => '3000.00']);
        $this->createPreviousIncome($employee, '80000.00', '3000.00');

        $runId = $this->computeAnnualizationRun($employee);

        $line = $this->findLine(PayrollRun::findOrFail($runId), $employee);
        $this->assertSame(['WITHHOLDING_TAX' => '5500.00'], $this->listItemAmounts($line));
        $this->assertSame(['0.00', '5500.00', true, ['negative_net']], [$line->gross_pay, $line->withholding_tax, $line->is_blocked, $line->blockers]);
        $this->approveRunViaApi($runId)->assertUnprocessable()->assertJsonPath('errors.run.0', PayrollRunApproval::BLOCKED_MESSAGE);
        $this->assertSame(0, TaxAnnualization::count());
    }

    public function test_approval_stores_one_result_per_employee_and_year(): void
    {
        $employee = $this->createRefundEmployee();
        $firstRunId = $this->computeAnnualizationRun($employee);

        $this->approveRunViaApi($firstRunId)->assertOk();
        $this->assertSame(['4500.00', $firstRunId], [TaxAnnualization::sole()->tax_refund, TaxAnnualization::sole()->payroll_run_id]);
        $this->assertSame($this->findLine(PayrollRun::findOrFail($firstRunId), $employee)->id, TaxAnnualization::sole()->payroll_run_line_id);

        $secondRunId = $this->computeAnnualizationRun($employee);
        $this->approveRunViaApi($secondRunId)->assertOk();

        $result = TaxAnnualization::sole();
        $this->assertSame([self::YEAR, $secondRunId, '0.00', '0.00'], [$result->year, $result->payroll_run_id, $result->tax_refund, $result->additional_tax]);
    }

    public function test_the_stored_results_list_is_paginated_with_the_resource_keys(): void
    {
        $employee = $this->createRefundEmployee();
        $this->approveRunViaApi($this->computeAnnualizationRun($employee))->assertOk();

        $response = $this->actAsHr()->getJson(self::TAX_ANNUALIZATIONS_URL.'?year=2091')->assertOk();

        $this->assertSame(['tax_annualizations', 'meta'], array_keys($response->json()));
        $this->assertSame(self::PAGE_META_KEYS, array_keys($response->json('meta')));
        $this->assertSame(self::RESULT_KEYS, array_keys($response->json('tax_annualizations.0')));
        $this->assertSame(['id', 'run_number'], array_keys($response->json('tax_annualizations.0.payroll_run')));
        $this->assertSame(['tax_annualizations:2091'], $this->readLastAuditFields('payroll_view'));
        $this->actAsHr()->getJson(self::TAX_ANNUALIZATIONS_URL.'?year=2091&search=nobody-with-this-name')->assertOk()->assertJsonPath('meta.total', 0);
        $this->actAsHr()->getJson(self::TAX_ANNUALIZATIONS_URL.'?year=2090')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_a_refund_run_posts_a_debit_to_withholding_taxes_payable(): void
    {
        $employee = $this->createRefundEmployee();
        $runId = $this->computeAnnualizationRun($employee);

        $this->approveRunViaApi($runId)->assertOk()->assertJsonPath('payroll_run.status', 'posted');

        $entry = $this->mapEntryByCode($this->findRunEntry(PayrollRun::findOrFail($runId)));
        $this->assertSame(['4500.00', '0.00'], $entry['2100']);
        $this->assertSame(['0.00', '4500.00'], $entry['2130']);
    }

    public function test_store_refuses_employees_with_open_runs_in_the_year(): void
    {
        $employee = $this->createRefundEmployee();
        $separated = $this->createSeparatedEmployee();
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'off_cycle', 'pay_date' => '2091-05-01', 'employee_ids' => [$employee->id]])->assertCreated();

        $openResponse = $this->createAnnualizationRun([$employee->id])->assertUnprocessable();
        $separatedResponse = $this->createAnnualizationRun([$separated->id])->assertUnprocessable();

        $this->assertSame(sprintf('Employee %s has a payroll run of the year that is not approved or cancelled yet.', $employee->employee_no), $openResponse->json('errors')['employee_ids.0'][0]);
        $this->assertSame(sprintf('Employee %s is separated. Final pay annualizes the separation year.', $separated->employee_no), $separatedResponse->json('errors')['employee_ids.0'][0]);
        $this->createAnnualizationRun([$employee->id], '2092-01-15')->assertCreated();
    }

    public function test_preview_and_store_validate_the_input(): void
    {
        $employee = $this->createRefundEmployee();

        $this->actAsHr()->getJson(self::ANNUALIZATION_URL)->assertUnprocessable()->assertJsonValidationErrors(['year']);
        $this->actAsHr()->getJson(self::ANNUALIZATION_URL.'?year=1999')->assertUnprocessable()->assertJsonValidationErrors(['year']);
        $this->actAsHr()->getJson(self::ANNUALIZATION_URL.'?year=2010')->assertUnprocessable()->assertJsonValidationErrors(['statutory_tables']);
        $this->actAsHr()->postJson(self::ANNUALIZATION_RUNS_URL, [])->assertUnprocessable()->assertJsonValidationErrors(['pay_date', 'employee_ids']);
        $this->createAnnualizationRun([$employee->id], '31-12-2091')->assertUnprocessable()->assertJsonValidationErrors(['pay_date']);
        $this->createAnnualizationRun([999999])->assertUnprocessable()->assertJsonValidationErrors(['employee_ids.0']);

        $response = $this->actAsHr()->getJson(self::ANNUALIZATION_URL.'?year=2091')->assertOk();

        $this->assertSame(['annualization', 'employees', 'meta'], array_keys($response->json()));
        $this->assertSame(['year', 'withholding_version_id'], array_keys($response->json('annualization')));
        $this->assertSame(self::ANNUALIZATION_ROW_KEYS, array_keys($response->json('employees.0')));
        $this->assertSame(['330000.00', '12000.00', '4500.00', true, false, null], [
            $response->json('employees.0.annual_taxable_compensation'), $response->json('employees.0.annual_tax_due'), $response->json('employees.0.tax_refund'),
            $response->json('employees.0.has_previous_employer'), $response->json('employees.0.has_open_runs'), $response->json('employees.0.stored'),
        ]);
        $this->assertSame(['annualization:2091'], $this->readLastAuditFields('payroll_view'));
    }

    public function test_a_later_run_of_an_annualized_year_is_refused_approval(): void
    {
        $employee = $this->createRefundEmployee();
        $this->approveRunViaApi($this->computeAnnualizationRun($employee))->assertOk();
        $reannualizationRunId = $this->computeAnnualizationRun($employee);
        $honorariumRunId = $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'off_cycle', 'pay_date' => '2091-12-31', 'employee_ids' => [$employee->id]])->assertCreated()->json('payroll_run.id');
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$honorariumRunId.'/adjustments', ['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('HONORARIUM')->id, 'amount' => '1000.00', 'reason' => 'Late pay'])->assertCreated();
        $this->computeViaApi($honorariumRunId)->assertOk();

        $this->approveRunViaApi($honorariumRunId)->assertUnprocessable()->assertJsonPath('errors.run.0', sprintf(PayrollRunApproval::ANNUALIZED_MESSAGE, $employee->employee_no, self::YEAR));

        $this->approveRunViaApi($reannualizationRunId)->assertOk();
    }

    public function test_an_interrupted_approval_stores_no_result(): void
    {
        $employee = $this->createRefundEmployee();
        $runId = $this->computeAnnualizationRun($employee);
        $isArmed = true;
        PayrollRun::updating(function (PayrollRun $run) use (&$isArmed) {
            if ($isArmed && $run->status === PayrollRun::STATUS_APPROVED) {
                throw new RuntimeException('Interrupted after the result row');
            }
        });

        $this->approveRunViaApi($runId)->assertStatus(500);
        $isArmed = false;

        $this->assertSame(0, TaxAnnualization::count());
        $this->assertSame(PayrollRun::STATUS_COMPUTED, PayrollRun::findOrFail($runId)->status);
    }
}
