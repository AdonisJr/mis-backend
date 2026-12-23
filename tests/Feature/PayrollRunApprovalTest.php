<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeRecurringItem;
use App\Models\PayPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollRunAdjustment;
use App\Models\TimeCorrection;
use App\Models\User;
use App\Support\PayrollRunApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollRunApprovalTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    // a computed run of the first fortnight with one full-time employee, prepared by hr
    private function createComputedRun(): array
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));

        return [$this->computeRun($this->createRegularRun($period)), $employee, $period];
    }

    private function approveAsAdmin(PayrollRun $run): TestResponse
    {
        return $this->actAsAdmin()->putJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/approve');
    }

    private function assertNotApproved(PayrollRun $run, PayPeriod $period): void
    {
        $this->assertSame('computed', $run->fresh()->status);
        $this->assertNull($run->fresh()->run_number);
        $this->assertSame('open', $period->fresh()->status);
    }

    public function test_an_admin_who_is_not_a_preparer_approves_and_the_run_gets_a_number(): void
    {
        [$run, $employee, $period] = $this->createComputedRun();

        $response = $this->approveAsAdmin($run)->assertOk();

        $this->assertSame(self::RUN_KEYS, array_keys($response->json('payroll_run')));
        $response->assertJsonPath('payroll_run.status', 'approved')
            ->assertJsonPath('payroll_run.run_number', 'PR-000001')
            ->assertJsonPath('payroll_run.approved_by.id', User::where('email', 'acting@admin.test')->value('id'))
            ->assertJsonPath('payroll_run.can_edit', false)
            ->assertJsonPath('payroll_run.can_approve', false);
        $this->assertSame('in_payroll', $period->fresh()->status);
        $this->assertNotNull($run->fresh()->approved_at);
        $this->assertSame(1, $run->lines()->count());
    }

    public function test_an_admin_who_created_the_run_cannot_approve_it(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));
        $runId = $this->actAsAdmin()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'regular', 'pay_period_id' => $period->id])->assertCreated()->json('payroll_run.id');
        $this->actAsAdmin()->putJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/compute')->assertOk();

        $this->actAsAdmin()->putJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/approve')
            ->assertUnprocessable()
            ->assertJsonPath('errors.approver.0', PayrollRunApproval::OWN_APPROVAL_MESSAGE);

        $this->assertNotApproved(PayrollRun::findOrFail($runId), $period);
    }

    public function test_an_admin_who_adjusted_cannot_approve(): void
    {
        [$run, $employee, $period] = $this->createComputedRun();
        $other = $this->createPaidEmployee('monthly', '20000.00');
        $this->logFullDays($other, $this->listWeekdays('2030-09-02', '2030-09-13'));
        $this->computeRun($run);
        $adjustmentTypeId = $this->findType('HONORARIUM')->id;

        $this->actAsAdmin()->postJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/adjustments', ['employee_id' => $employee->id, 'pay_item_type_id' => $adjustmentTypeId, 'amount' => '100.00', 'reason' => 'Bonus'])->assertCreated();
        $this->approveAsAdmin($run)->assertUnprocessable()->assertJsonPath('errors.approver.0', PayrollRunApproval::OWN_APPROVAL_MESSAGE);
        $this->assertNotApproved($run, $period);
    }

    public function test_an_admin_who_excluded_an_employee_cannot_approve(): void
    {
        [$run, $employee, $period] = $this->createComputedRun();
        $other = $this->createPaidEmployee('monthly', '20000.00');
        $this->computeRun($run);

        $this->actAsAdmin()->postJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/exclusions', ['employee_id' => $other->id, 'reason' => 'On hold'])->assertCreated();

        $this->approveAsAdmin($run)->assertUnprocessable()->assertJsonPath('errors.approver.0', PayrollRunApproval::OWN_APPROVAL_MESSAGE);
        $this->assertNotApproved($run, $period);
    }

    public function test_c5_adding_then_deleting_an_adjustment_still_makes_the_admin_a_preparer(): void
    {
        [$run, $employee, $period] = $this->createComputedRun();
        $adjustmentTypeId = $this->findType('HONORARIUM')->id;

        $adjustmentId = $this->actAsAdmin()->postJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/adjustments', ['employee_id' => $employee->id, 'pay_item_type_id' => $adjustmentTypeId, 'amount' => '100.00', 'reason' => 'Bonus'])
            ->assertCreated()->json('adjustment.id');
        $this->actAsAdmin()->deleteJson(self::PAYROLL_ADJUSTMENTS_URL.'/'.$adjustmentId)->assertNoContent();

        $this->assertSame(0, PayrollRunAdjustment::count());
        $this->approveAsAdmin($run)->assertUnprocessable()->assertJsonPath('errors.approver.0', PayrollRunApproval::OWN_APPROVAL_MESSAGE);
        $this->assertNotApproved($run, $period);
    }

    public function test_an_admin_who_only_recomputed_or_viewed_the_run_can_approve(): void
    {
        [$run, $employee, $period] = $this->createComputedRun();

        $this->actAsAdmin()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id)->assertOk();
        $this->actAsAdmin()->putJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/compute')->assertOk();

        $this->approveAsAdmin($run)->assertOk()->assertJsonPath('payroll_run.status', 'approved');
    }

    public function test_a_draft_run_cannot_be_approved(): void
    {
        $run = $this->createRegularRun($this->createPeriod());

        $this->approveAsAdmin($run)->assertUnprocessable()->assertJsonPath('errors.status.0', PayrollRunApproval::NOT_COMPUTED_MESSAGE);
    }

    public function test_a_run_with_a_blocked_line_cannot_be_approved(): void
    {
        $period = $this->createPeriod();
        $this->createScheduledEmployee(['pay_basis' => 'monthly']);
        $run = $this->computeRun($this->createRegularRun($period));

        $this->approveAsAdmin($run)->assertUnprocessable()->assertJsonPath('errors.run.0', PayrollRunApproval::BLOCKED_MESSAGE);
        $this->assertNotApproved($run, $period);
    }

    public function test_a_run_with_no_employees_cannot_be_approved(): void
    {
        $period = $this->createPeriod();
        $run = PayrollRun::factory()->regular($period)->computed()->create();

        $this->approveAsAdmin($run)->assertUnprocessable()->assertJsonPath('errors.run.0', PayrollRunApproval::EMPTY_MESSAGE);
    }

    public function test_regular_runs_are_approved_in_period_order(): void
    {
        [$firstRun, $employee, $firstPeriod] = $this->createComputedRun();
        $secondPeriod = $this->createSecondPeriod();
        $this->logFullDays($employee, $this->listWeekdays('2030-09-16', '2030-09-19'));
        $secondRun = $this->computeRun($this->createRegularRun($secondPeriod));

        $this->approveAsAdmin($secondRun)->assertUnprocessable()->assertJsonPath('errors.run.0', PayrollRunApproval::EARLIER_PERIOD_MESSAGE);
        $this->approveAsAdmin($firstRun)->assertOk();
        // the first approval settles carried days the second run had not seen, so it must be computed again
        $this->approveAsAdmin($secondRun)->assertUnprocessable()->assertJsonPath('errors.run.0', PayrollRunApproval::INPUTS_CHANGED_MESSAGE);
        $this->computeRun($secondRun);
        $this->approveAsAdmin($secondRun)->assertOk()->assertJsonPath('payroll_run.run_number', 'PR-000002');

        $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$firstRun->id.'/cancel', ['reason' => 'Late'])->assertUnprocessable();
        $this->assertSame('in_payroll', $firstPeriod->fresh()->status);
    }

    public function test_c2_an_input_that_changes_after_the_compute_is_refused_and_nothing_is_saved(): void
    {
        [$run, $employee, $period] = $this->createComputedRun();
        $changes = [
            'correction' => fn () => TimeCorrection::factory()->approved()->create(['employee_id' => $employee->id, 'date' => '2030-09-04', 'time_in' => '09:30:00', 'time_out' => '16:30:00']),
            'rate' => fn () => $this->changeRate($employee, '33000.00', '2030-09-09'),
            'loan' => fn () => EmployeeLoan::factory()->create(['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('SSS_LOAN')->id, 'amortization' => '500.00', 'start_date' => '2020-01-01']),
            'recurring item' => fn () => EmployeeRecurringItem::factory()->create(['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('CASH_ADVANCE')->id, 'amount' => '200.00', 'start_date' => '2020-01-01']),
            'holiday' => fn () => $this->addHoliday('2030-09-10'),
        ];

        foreach ($changes as $caseName => $change) {
            $change();

            $this->approveAsAdmin($run)->assertUnprocessable()->assertJsonPath('errors.run.0', PayrollRunApproval::INPUTS_CHANGED_MESSAGE);
            $this->assertNotApproved($run, $period);
            $this->assertSame(0, DB::table('payroll_carried_days')->count(), $caseName);
        }

        $this->computeRun($run);
        $this->approveAsAdmin($run)->assertOk();
    }

    public function test_c4_approving_twice_or_cancelling_after_approval_is_refused_and_uses_one_number(): void
    {
        [$run, $employee, $period] = $this->createComputedRun();

        $this->approveAsAdmin($run)->assertOk();
        $this->approveAsAdmin($run)->assertUnprocessable()->assertJsonPath('errors.status.0', PayrollRunApproval::NOT_COMPUTED_MESSAGE);
        $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/cancel', ['reason' => 'Oops'])->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->assertSame('PR-000001', $run->fresh()->run_number);
        $this->assertSame(1, PayrollRun::whereNotNull('run_number')->count());
        $this->assertSame(1, DB::table('receipt_counters')->where('series', 'payroll_run')->value('last_number'));
    }

    public function test_a_period_that_is_no_longer_open_cannot_be_approved(): void
    {
        [$run, $employee, $period] = $this->createComputedRun();
        $period->forceFill(['status' => PayPeriod::STATUS_IN_PAYROLL])->save();

        $this->approveAsAdmin($run)->assertUnprocessable()->assertJsonPath('errors.run.0', PayrollRunApproval::PERIOD_NOT_OPEN_MESSAGE);
    }
}
