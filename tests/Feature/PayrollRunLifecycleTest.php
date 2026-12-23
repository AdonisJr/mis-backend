<?php

namespace Tests\Feature;

use App\Http\Controllers\PayPeriodController;
use App\Http\Controllers\PayrollRunController;
use App\Models\PayPeriod;
use App\Models\PayrollRun;
use App\Models\User;
use App\Support\PayrollRunEditor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollRunLifecycleTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    public function test_hr_creates_a_regular_run_as_a_draft_and_becomes_its_preparer(): void
    {
        $period = $this->createPeriod();

        $response = $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'regular', 'pay_period_id' => $period->id])->assertCreated();

        $this->assertSame(self::RUN_KEYS, array_keys($response->json('payroll_run')));
        $response->assertJsonPath('payroll_run.status', 'draft')
            ->assertJsonPath('payroll_run.type', 'regular')
            ->assertJsonPath('payroll_run.run_number', null)
            ->assertJsonPath('payroll_run.as_of', null)
            ->assertJsonPath('payroll_run.pay_date', '2030-09-13')
            ->assertJsonPath('payroll_run.pay_period.id', $period->id)
            ->assertJsonPath('payroll_run.pay_period.pay_frequency', 'semi_monthly')
            ->assertJsonPath('payroll_run.prepared_by.id', $this->findPreparer()->id)
            ->assertJsonPath('payroll_run.is_preparer', true)
            ->assertJsonPath('payroll_run.can_approve', false)
            ->assertJsonPath('payroll_run.totals.employee_count', 0);
        $run = PayrollRun::findOrFail($response->json('payroll_run.id'));
        $this->assertSame('2030-09-01', $run->month_start->toDateString());
        $this->assertTrue($run->isPreparedBy($this->findPreparer()));
    }

    public function test_the_fields_depend_on_the_run_type(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $invalidCases = [
            'no body' => [[], 'type'],
            'unknown type' => [['type' => 'other'], 'type'],
            'regular without a period' => [['type' => 'regular'], 'pay_period_id'],
            'regular with a pay date' => [['type' => 'regular', 'pay_period_id' => $period->id, 'pay_date' => '2030-09-30'], 'pay_date'],
            'regular with employees' => [['type' => 'regular', 'pay_period_id' => $period->id, 'employee_ids' => [$employee->id]], 'employee_ids'],
            'regular with an unknown period' => [['type' => 'regular', 'pay_period_id' => self::MISSING_ID], 'pay_period_id'],
            'off-cycle with a period' => [['type' => 'off_cycle', 'pay_period_id' => $period->id, 'pay_date' => '2030-09-30', 'employee_ids' => [$employee->id]], 'pay_period_id'],
            'off-cycle without a date' => [['type' => 'off_cycle', 'employee_ids' => [$employee->id]], 'pay_date'],
            'off-cycle with a bad date' => [['type' => 'off_cycle', 'pay_date' => '30/09/2030', 'employee_ids' => [$employee->id]], 'pay_date'],
            'off-cycle without employees' => [['type' => 'off_cycle', 'pay_date' => '2030-09-30'], 'employee_ids'],
            'off-cycle with no employees listed' => [['type' => 'off_cycle', 'pay_date' => '2030-09-30', 'employee_ids' => []], 'employee_ids'],
            'off-cycle with a repeated employee' => [['type' => 'off_cycle', 'pay_date' => '2030-09-30', 'employee_ids' => [$employee->id, $employee->id]], 'employee_ids.1'],
            'off-cycle with an unknown employee' => [['type' => 'off_cycle', 'pay_date' => '2030-09-30', 'employee_ids' => [self::MISSING_ID]], 'employee_ids.0'],
            'off-cycle with too many employees' => [['type' => 'off_cycle', 'pay_date' => '2030-09-30', 'employee_ids' => range(1, 501)], 'employee_ids'],
        ];

        foreach ($invalidCases as $caseName => [$payload, $errorKey]) {
            $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, $payload)->assertUnprocessable()->assertJsonValidationErrors($errorKey);
        }

        $this->assertSame(0, PayrollRun::count());
    }

    public function test_a_period_that_is_not_open_gets_no_run(): void
    {
        $period = $this->createPeriod(PayPeriod::STATUS_IN_PAYROLL);

        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'regular', 'pay_period_id' => $period->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.pay_period_id.0', PayrollRunController::PERIOD_NOT_OPEN_MESSAGE);
    }

    public function test_a_period_with_a_live_run_gets_no_second_one(): void
    {
        $period = $this->createPeriod();

        foreach (PayrollRun::LIVE_STATUSES as $status) {
            $run = PayrollRun::factory()->regular($period)->create();
            $run->forceFill(['status' => $status])->save();

            $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'regular', 'pay_period_id' => $period->id])
                ->assertUnprocessable()
                ->assertJsonPath('errors.pay_period_id.0', PayrollRunController::HAS_RUN_MESSAGE);
            $run->delete();
        }

        $this->assertSame(0, PayrollRun::count());
    }

    public function test_a_cancelled_run_lets_the_period_get_a_new_one(): void
    {
        $period = $this->createPeriod();
        PayrollRun::factory()->regular($period)->cancelled()->create();

        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'regular', 'pay_period_id' => $period->id])->assertCreated();

        $this->assertSame(2, PayrollRun::where('pay_period_id', $period->id)->count());
    }

    public function test_c3_two_creates_for_one_period_leave_one_run(): void
    {
        $period = $this->createPeriod();
        $isRaced = false;
        // a second create commits right after this one took the period lock, like a concurrent request would
        DB::listen(function ($query) use (&$isRaced, $period) {
            if ($isRaced || ! str_starts_with($query->sql, 'select * from "pay_periods"')) {
                return;
            }

            $isRaced = true;
            PayrollRun::factory()->regular($period)->create();
        });

        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'regular', 'pay_period_id' => $period->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pay_period_id');

        $this->assertTrue($isRaced);
    }

    public function test_a_period_before_an_approved_one_gets_no_run(): void
    {
        $firstPeriod = $this->createPeriod();
        $secondPeriod = $this->createSecondPeriod();
        PayrollRun::factory()->regular($secondPeriod)->approved()->create();

        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'regular', 'pay_period_id' => $firstPeriod->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.pay_period_id.0', PayrollRunController::LATER_PERIOD_MESSAGE);
    }

    public function test_the_list_filters_and_orders_newest_pay_date_first(): void
    {
        $period = $this->createPeriod();
        $regular = PayrollRun::factory()->regular($period)->create();
        $offCycleOld = PayrollRun::factory()->create(['pay_date' => '2030-01-15', 'month_start' => '2030-01-01']);
        $offCycleSame = PayrollRun::factory()->computed()->create(['pay_date' => '2030-09-13', 'month_start' => '2030-09-01']);

        $response = $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL)->assertOk();

        $this->assertSame([$offCycleSame->id, $regular->id, $offCycleOld->id], array_column($response->json('payroll_runs'), 'id'));
        $this->assertSame(self::RUN_KEYS, array_keys($response->json('payroll_runs.0')));
        $this->assertSame(1, $response->json('meta.current_page'));
        $filterCases = [
            'status=computed' => [['status' => 'computed'], [$offCycleSame->id]],
            'type=regular' => [['type' => 'regular'], [$regular->id]],
            'pay_period_id' => [['pay_period_id' => $period->id], [$regular->id]],
            'date_from' => [['date_from' => '2030-09-13'], [$offCycleSame->id, $regular->id]],
            'date_to' => [['date_to' => '2030-09-12'], [$offCycleOld->id]],
            'date range' => [['date_from' => '2030-01-15', 'date_to' => '2030-01-15'], [$offCycleOld->id]],
        ];

        foreach ($filterCases as $caseName => [$query, $expectedIds]) {
            $found = $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'?'.http_build_query($query))->assertOk()->json('payroll_runs');

            $this->assertSame($expectedIds, array_column($found, 'id'), $caseName);
        }

        $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'?status=bogus')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'?date_from=2030-09-13&date_to=2030-09-01')->assertUnprocessable()->assertJsonValidationErrors('date_to');
    }

    public function test_the_status_filter_accepts_posted_and_paid(): void
    {
        $posted = PayrollRun::factory()->posted()->create(['pay_date' => '2030-09-13', 'month_start' => '2030-09-01']);
        $paid = PayrollRun::factory()->paid()->create(['pay_date' => '2030-08-15', 'month_start' => '2030-08-01']);
        $idsByStatus = ['posted' => $posted->id, 'paid' => $paid->id];

        foreach ($idsByStatus as $status => $runId) {
            $found = $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'?status='.$status)->assertOk()->json('payroll_runs');

            $this->assertSame([$runId], array_column($found, 'id'), $status);
        }
    }

    public function test_compute_moves_a_draft_to_computed_and_stores_the_totals(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));
        $run = $this->createRegularRun($period);

        $response = $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/compute')->assertOk();

        $this->assertSame(self::RUN_KEYS, array_keys($response->json('payroll_run')));
        $response->assertJsonPath('payroll_run.status', 'computed')
            ->assertJsonPath('payroll_run.totals.employee_count', 1)
            ->assertJsonPath('payroll_run.totals.gross_pay', '15000.00')
            ->assertJsonPath('payroll_run.totals.net_pay', '14312.55')
            ->assertJsonPath('payroll_run.computed_by.id', $this->findPreparer()->id)
            ->assertJsonPath('payroll_run.as_of', '2030-09-15')
            ->assertJsonPath('payroll_run.can_edit', true);
        $this->assertFalse($run->refresh()->isPreparedBy(User::factory()->create()));
    }

    public function test_cancel_needs_a_reason_and_keeps_the_run(): void
    {
        $run = $this->createRegularRun($this->createPeriod());

        $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/cancel', [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/cancel', ['reason' => str_repeat('a', 501)])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $response = $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/cancel', ['reason' => 'Wrong period'])->assertOk();

        $response->assertJsonPath('payroll_run.status', 'cancelled')
            ->assertJsonPath('payroll_run.cancel_reason', 'Wrong period')
            ->assertJsonPath('payroll_run.cancelled_by.id', $this->findPreparer()->id)
            ->assertJsonPath('payroll_run.can_edit', false)
            ->assertJsonPath('payroll_run.can_cancel', false);
        $this->assertSame('cancelled', $run->refresh()->status);
    }

    public function test_an_approved_or_cancelled_run_cannot_be_computed_or_cancelled(): void
    {
        $period = $this->createPeriod();
        $approved = PayrollRun::factory()->regular($period)->approved()->create();
        $cancelled = PayrollRun::factory()->regular($this->createSecondPeriod())->cancelled()->create();

        foreach ([$approved, $cancelled] as $run) {
            $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/compute')
                ->assertUnprocessable()->assertJsonPath('errors.status.0', PayrollRunEditor::NOT_EDITABLE_MESSAGE);
            $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/cancel', ['reason' => 'Late'])
                ->assertUnprocessable()->assertJsonPath('errors.status.0', PayrollRunEditor::NOT_EDITABLE_MESSAGE);
        }

        $this->assertSame('approved', $approved->refresh()->status);
    }

    public function test_a_period_with_a_run_cannot_be_deleted_even_when_the_run_is_cancelled(): void
    {
        $period = $this->createPeriod();
        PayrollRun::factory()->regular($period)->cancelled()->create();

        $this->actAsHr()->deleteJson(self::HR_URL.'/pay-periods'.'/'.$period->id)
            ->assertUnprocessable()
            ->assertExactJson(['message' => PayPeriodController::HAS_RUN_MESSAGE]);

        $this->assertNotNull($period->fresh());
    }
}
