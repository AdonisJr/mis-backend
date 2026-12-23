<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayItemType;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\TaxExemptionCeiling;
use App\Support\PayrollRunApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\InteractsWithYearEndPayroll;
use Tests\TestCase;

class ThirteenthMonthRunTest extends TestCase
{
    use InteractsWithYearEndPayroll;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function createExample21Year(Employee $employee): void
    {
        $this->addBasicItems($this->createLockedYearLine($employee, ['pay_date' => '2091-06-30']), '1200000.00');
    }

    public function test_the_preview_lists_the_example_19_figures_and_writes_an_audit_row(): void
    {
        $employee = $this->createYearEndEmployee();
        $this->createExample19Year($employee);
        $separated = $this->createSeparatedEmployee();
        $this->addBasicItems($this->createLockedYearLine($separated, ['pay_date' => '2091-03-31']), '50000.00');

        $response = $this->actAsHr()->getJson(self::THIRTEENTH_MONTH_URL.'?year=2091')->assertOk();

        $response->assertJsonPath('thirteenth_month', ['year' => 2091, 'eligibility_date' => '2091-11-24', 'ceiling' => '90000.00', 'percent' => null]);
        $this->assertSame(['thirteenth_month', 'employees', 'meta'], array_keys($response->json()));
        $this->assertSame(['current_page', 'last_page', 'per_page', 'total'], array_keys($response->json('meta')));
        $this->assertCount(1, $response->json('employees'));
        $row = $response->json('employees.0');
        $this->assertSame(self::THIRTEENTH_MONTH_FIGURE_KEYS, array_keys($row));
        $this->assertSame(self::EMPLOYEE_BRIEF_KEYS, array_keys($row['employee']));
        $this->assertSame([true, '313200.00', '3825.00', '309375.00', '25781.25', '0.00', '0.00', '25781.25', '25781.25', '0.00'], [
            $row['is_eligible'], $row['basic_pay'], $row['basic_deductions'], $row['thirteenth_month_basic'], $row['entitlement'],
            $row['paid_to_date'], $row['exempt_paid_to_date'], $row['due'], $row['exempt'], $row['taxable'],
        ]);
        $this->assertSame(['thirteenth_month:2091'], $this->readLastAuditFields('payroll_view'));
    }

    public function test_the_preview_applies_the_percent_and_validates_the_query(): void
    {
        $this->createExample19Year($this->createYearEndEmployee());

        $this->actAsHr()->getJson(self::THIRTEENTH_MONTH_URL.'?year=2091&percent=50')->assertOk()->assertJsonPath('employees.0.due', '12890.63')->assertJsonPath('thirteenth_month.percent', 50);
        $this->actAsHr()->getJson(self::THIRTEENTH_MONTH_URL)->assertUnprocessable()->assertJsonValidationErrors(['year']);
        $this->actAsHr()->getJson(self::THIRTEENTH_MONTH_URL.'?year=1999')->assertUnprocessable()->assertJsonValidationErrors(['year']);
        $this->actAsHr()->getJson(self::THIRTEENTH_MONTH_URL.'?year=2101')->assertUnprocessable()->assertJsonValidationErrors(['year']);
        $this->actAsHr()->getJson(self::THIRTEENTH_MONTH_URL.'?year=2091&percent=100')->assertUnprocessable()->assertJsonValidationErrors(['percent']);
        $this->actAsHr()->getJson(self::THIRTEENTH_MONTH_URL.'?year=2010')->assertUnprocessable()->assertJsonValidationErrors(['tax_exemption_ceilings']);
    }

    public function test_a_full_run_is_created_with_its_purpose_members_and_preparer(): void
    {
        $employee = $this->createYearEndEmployee();

        $response = $this->createThirteenthMonthRun([$employee->id])->assertCreated();

        $response->assertJsonPath('payroll_run.type', 'off_cycle')->assertJsonPath('payroll_run.purpose', 'thirteenth_month')
            ->assertJsonPath('payroll_run.thirteenth_month_percent', null)->assertJsonPath('payroll_run.status', 'draft')->assertJsonPath('payroll_run.pay_date', '2091-12-15');
        $run = PayrollRun::findOrFail($response->json('payroll_run.id'));
        $this->assertSame([$employee->id], $run->members()->pluck('employee_id')->all());
        $this->assertTrue($run->isPreparedBy($this->findPreparer()));
        $this->assertSame('2091-12-01', $run->month_start->toDateString());
    }

    public function test_example_21_the_compute_splits_the_pay_into_the_exempt_and_the_taxable_item(): void
    {
        $employee = $this->createYearEndEmployee();
        $this->createExample21Year($employee);
        $runId = $this->createThirteenthMonthRun([$employee->id])->assertCreated()->json('payroll_run.id');

        $this->computeViaApi($runId)->assertOk();

        $line = $this->findLine(PayrollRun::findOrFail($runId), $employee);
        $this->assertSame(['THIRTEENTH_MONTH' => '90000.00', 'THIRTEENTH_TAXABLE' => '10000.00'], $this->listItemAmounts($line));
        $this->assertSame(['100000.00', '10000.00'], [$line->gross_pay, $line->taxable_pay]);
        $this->assertSame('13th month 2091', $line->items->first()->remarks);
    }

    public function test_a_split_pays_the_percent_first_and_the_balance_next(): void
    {
        $employee = $this->createYearEndEmployee();
        $this->createExample19Year($employee);
        $firstRunId = $this->createThirteenthMonthRun([$employee->id], 50)->assertCreated()->json('payroll_run.id');
        $this->computeViaApi($firstRunId)->assertOk();
        $this->approveRunViaApi($firstRunId)->assertOk();
        $secondRunId = $this->createThirteenthMonthRun([$employee->id])->assertCreated()->json('payroll_run.id');

        $this->computeViaApi($secondRunId)->assertOk();

        $firstLine = $this->findLine(PayrollRun::findOrFail($firstRunId), $employee);
        $secondLine = $this->findLine(PayrollRun::findOrFail($secondRunId), $employee);
        $this->assertSame(['THIRTEENTH_MONTH' => '12890.63'], $this->listItemAmounts($firstLine));
        $this->assertSame(['THIRTEENTH_MONTH' => '12890.62'], $this->listItemAmounts($secondLine));
        $this->actAsHr()->getJson(self::THIRTEENTH_MONTH_URL.'?year=2091')->assertOk()->assertJsonPath('employees.0.paid_to_date', '12890.63')->assertJsonPath('employees.0.due', '12890.62');
    }

    public function test_one_month_of_service_is_inclusive_on_the_edge(): void
    {
        $onTheEdge = $this->createYearEndEmployee(['hire_date' => '2091-11-15']);
        $oneDayShort = $this->createYearEndEmployee(['hire_date' => '2091-11-16']);

        $this->createThirteenthMonthRun([$onTheEdge->id])->assertCreated();
        $response = $this->createThirteenthMonthRun([$oneDayShort->id])->assertUnprocessable();

        $response->assertJsonValidationErrors(['employee_ids.0']);
        $this->assertSame(sprintf('Employee %s has less than one month of service on the pay date.', $oneDayShort->employee_no), $response->json('errors')['employee_ids.0'][0]);
    }

    public function test_one_month_before_march_31_is_february_28(): void
    {
        $onTheEdge = $this->createYearEndEmployee(['hire_date' => '2091-02-28']);
        $oneDayShort = $this->createYearEndEmployee(['hire_date' => '2091-03-01']);

        $this->createThirteenthMonthRun([$onTheEdge->id], null, '2091-03-31')->assertCreated();
        $this->createThirteenthMonthRun([$oneDayShort->id], null, '2091-03-31')->assertUnprocessable()->assertJsonValidationErrors(['employee_ids.0']);
    }

    public function test_a_missing_ceiling_or_year_end_type_blocks_compute(): void
    {
        $employee = $this->createYearEndEmployee();
        $runId = $this->createThirteenthMonthRun([$employee->id])->assertCreated()->json('payroll_run.id');
        DB::table('tax_exemption_ceilings')->delete();

        $this->computeViaApi($runId)->assertUnprocessable()->assertJsonValidationErrors(['tax_exemption_ceilings']);

        TaxExemptionCeiling::factory()->create(['effective_from' => '2018-01-01', 'amount' => '90000.00']);
        PayItemType::where('code', PayItemType::CODE_THIRTEENTH_TAXABLE)->delete();

        $this->computeViaApi($runId)->assertUnprocessable()->assertJsonValidationErrors(['pay_item_types']);
    }

    public function test_store_validates_the_body(): void
    {
        $employee = $this->createYearEndEmployee();

        $this->createThirteenthMonthRun([$employee->id], 0)->assertUnprocessable()->assertJsonValidationErrors(['percent']);
        $this->createThirteenthMonthRun([$employee->id], 100)->assertUnprocessable()->assertJsonValidationErrors(['percent']);
        $this->actAsHr()->postJson(self::THIRTEENTH_MONTH_RUNS_URL, ['pay_date' => '2091-12-15', 'percent' => '50', 'employee_ids' => [$employee->id]])->assertCreated()->assertJsonPath('payroll_run.thirteenth_month_percent', 50);
        $this->createThirteenthMonthRun(range(1, 501))->assertUnprocessable()->assertJsonValidationErrors(['employee_ids']);
        $this->createThirteenthMonthRun([999999])->assertUnprocessable()->assertJsonValidationErrors(['employee_ids.0']);
        $this->createThirteenthMonthRun([$employee->id], null, '15/12/2091')->assertUnprocessable()->assertJsonValidationErrors(['pay_date']);
        $this->createThirteenthMonthRun([$this->createSeparatedEmployee()->id])->assertUnprocessable()->assertJsonValidationErrors(['employee_ids.0']);
        $this->actAsHr()->postJson(self::THIRTEENTH_MONTH_RUNS_URL, [])->assertUnprocessable()->assertJsonValidationErrors(['pay_date', 'employee_ids']);
    }

    public function test_the_preparer_cannot_approve_and_another_admin_can(): void
    {
        $employee = $this->createYearEndEmployee();
        $this->createExample19Year($employee);
        $runId = $this->actAsAdmin()->postJson(self::THIRTEENTH_MONTH_RUNS_URL, ['pay_date' => '2091-12-15', 'employee_ids' => [$employee->id]])->assertCreated()->json('payroll_run.id');
        $this->actAsAdmin()->putJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/compute')->assertOk();

        $this->actAsAdmin()->putJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/approve')->assertUnprocessable()->assertJsonPath('errors.approver.0', PayrollRunApproval::OWN_APPROVAL_MESSAGE);
        $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/approve')->assertForbidden();
        $this->actAsUser($this->createOtherAdminUser())->putJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/approve')->assertOk();

        $this->assertNotSame(PayrollRun::STATUS_COMPUTED, PayrollRun::findOrFail($runId)->status);
    }

    public function test_a_thirteenth_month_run_posts_and_pays(): void
    {
        $employee = $this->createYearEndEmployee();
        $this->createExample19Year($employee);
        $run = PayrollRun::findOrFail($this->createThirteenthMonthRun([$employee->id])->assertCreated()->json('payroll_run.id'));
        $this->computeViaApi($run->id)->assertOk();
        $this->travelToManila('2092-01-10 12:00:00');

        $this->approveRunViaApi($run->id)->assertOk()->assertJsonPath('payroll_run.status', 'posted');
        $this->recordRunPayment($run, ['payment_date' => '2092-01-10'])->assertCreated()->assertJsonPath('payroll_run.status', 'paid');

        $entry = $this->findRunEntry($run);
        $this->assertSame(['25781.25', '0.00'], $this->mapEntryByCode($entry)['5020']);
        $this->assertSame(['0.00', '25781.25'], $this->mapEntryByCode($entry)['2130']);
        $this->assertSame(1, PayrollRunLine::where('payroll_run_id', $run->id)->count());
    }
}
