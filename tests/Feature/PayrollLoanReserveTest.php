<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollLoanReserveTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    private const LOANS_URL = self::HR_URL.'/loans';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    /** @return array{Employee, EmployeeLoan} a loan of 3000 paid 2000 a period, with the first fortnight approved */
    private function createLoanWithApprovedRun(): array
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $loan = EmployeeLoan::factory()->create([
            'employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('SSS_LOAN')->id,
            'principal' => '3000.00', 'amortization' => '2000.00', 'balance' => '3000.00', 'start_date' => '2020-01-01',
        ]);
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));
        $this->approveRun($this->computePeriod($this->createPeriod()));

        return [$employee, $loan];
    }

    /** @return array<string, mixed> */
    private function buildLoanPayload(EmployeeLoan $loan): array
    {
        return ['pay_item_type_id' => $loan->pay_item_type_id, 'principal' => '3000.00', 'amortization' => '1000.00', 'start_date' => '2020-01-01'];
    }

    public function test_c6_the_last_amortization_in_two_unpaid_runs_takes_only_what_is_left(): void
    {
        [$employee, $loan] = $this->createLoanWithApprovedRun();
        $this->logFullDays($employee, $this->listWeekdays('2030-09-16', '2030-09-19'));

        $secondRun = $this->computePeriod($this->createSecondPeriod());

        $this->assertSame('2000.00', PayrollRunItem::where('employee_loan_id', $loan->id)->orderBy('id')->first()->amount);
        $this->assertSame('1000.00', $this->listItemAmounts($this->findLine($secondRun, $employee))['SSS_LOAN']);
        $this->assertSame('3000.00', $loan->fresh()->balance);
    }

    public function test_a_loan_with_an_approved_deduction_cannot_be_edited(): void
    {
        [$employee, $loan] = $this->createLoanWithApprovedRun();

        $this->actAsHr()->putJson(self::LOANS_URL.'/'.$loan->id, $this->buildLoanPayload($loan))->assertUnprocessable()->assertExactJson(['message' => EmployeeLoan::RESERVED_MESSAGE]);

        $listed = $this->actAsHr()->getJson(self::HR_URL.'/employees/'.$employee->id.'/loans')->assertOk()->json('loans.0');
        $this->assertFalse($listed['is_editable']);
        $this->assertSame('2000.00', $loan->fresh()->amortization);
    }

    public function test_a_loan_with_an_approved_deduction_cannot_be_cancelled(): void
    {
        [$employee, $loan] = $this->createLoanWithApprovedRun();

        $this->actAsHr()->putJson(self::LOANS_URL.'/'.$loan->id.'/cancel')->assertUnprocessable()->assertExactJson(['message' => EmployeeLoan::RESERVED_MESSAGE]);

        $this->assertSame('active', $loan->fresh()->status);
    }

    public function test_an_adjustment_may_reach_the_available_balance_but_not_pass_it(): void
    {
        [$employee, $loan] = $this->createLoanWithApprovedRun();
        $adjustUrl = self::LOANS_URL.'/'.$loan->id.'/adjustments';
        $payload = ['reason' => 'Cash payment'];

        $this->actAsHr()->postJson($adjustUrl, [...$payload, 'amount' => '1000.01'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.amount.0', EmployeeLoan::EXCEEDS_AVAILABLE_MESSAGE);
        $this->actAsHr()->postJson($adjustUrl, [...$payload, 'amount' => '3000.01'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->actAsHr()->postJson($adjustUrl, [...$payload, 'amount' => '1000.00'])->assertCreated();

        $this->assertSame('2000.00', $loan->fresh()->balance);
    }

    public function test_a_draft_computed_or_cancelled_run_reserves_nothing(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $loan = EmployeeLoan::factory()->create(['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('SSS_LOAN')->id, 'principal' => '3000.00', 'amortization' => '2000.00', 'balance' => '3000.00', 'start_date' => '2020-01-01']);

        foreach ([PayrollRun::STATUS_DRAFT, PayrollRun::STATUS_COMPUTED, PayrollRun::STATUS_CANCELLED] as $status) {
            $run = PayrollRun::factory()->create();
            $run->forceFill(['status' => $status])->save();
            $line = PayrollRunLine::factory()->create(['payroll_run_id' => $run->id, 'employee_id' => $employee->id]);
            PayrollRunItem::factory()->loan($loan)->create(['payroll_run_line_id' => $line->id]);

            $this->assertTrue($loan->fresh()->isEditable(), $status);
            $this->assertSame('3000.00', (string) $loan->fresh()->calculateAvailableBalance(), $status);
        }

        $this->actAsHr()->putJson(self::LOANS_URL.'/'.$loan->id, $this->buildLoanPayload($loan))->assertOk();
    }
}
