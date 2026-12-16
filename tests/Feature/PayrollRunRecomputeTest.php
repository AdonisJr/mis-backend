<?php

namespace Tests\Feature;

use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Support\PayrollRunBuilder;
use App\Support\PayrollRunEditor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollRunRecomputeTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function computeUrl(PayrollRun $run): string
    {
        return self::PAYROLL_RUNS_URL.'/'.$run->id.'/compute';
    }

    public function test_a_whole_recompute_replaces_the_lines_with_fresh_ones(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));
        $run = $this->computeRun($this->createRegularRun($period));
        $firstLineId = $this->findLine($run, $employee)->id;
        $this->changeRate($employee, '33000.00', '2030-09-02');

        $this->actAsHr()->putJson($this->computeUrl($run))->assertOk()->assertJsonPath('payroll_run.totals.gross_pay', '16500.00');

        $line = $this->findLine($run, $employee);
        $this->assertNotSame($firstLineId, $line->id);
        $this->assertSame(1, $run->lines()->count());
    }

    public function test_one_employee_recompute_keeps_the_runs_data_date_and_the_other_lines(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $other = $this->createPaidEmployee('monthly', '20000.00');
        $run = $this->computeRun($this->createRegularRun($period));
        $dataThrough = $run->data_through->toDateString();
        $otherLineId = $this->findLine($run, $other)->id;
        $this->travelToManila('2030-09-25 12:00:00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));

        $this->actAsHr()->putJson($this->computeUrl($run), ['employee_id' => $employee->id])->assertOk();

        $run->refresh();
        $this->assertSame($dataThrough, $run->data_through->toDateString());
        $this->assertSame($otherLineId, $this->findLine($run, $other)->id);
        $this->assertSame('2030-09-15', $run->findAsOf()->toDateString());
    }

    public function test_a_one_employee_recompute_of_a_draft_run_is_refused(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $run = $this->createRegularRun($this->createPeriod());

        $this->actAsHr()->putJson($this->computeUrl($run), ['employee_id' => $employee->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_id.0', PayrollRunEditor::COMPUTE_FIRST_MESSAGE);
    }

    public function test_an_employee_who_is_not_in_the_run_is_refused(): void
    {
        $period = $this->createPeriod();
        $this->createPaidEmployee('monthly', '30000.00');
        $run = $this->computeRun($this->createRegularRun($period));
        $outsider = $this->createPaidEmployee('monthly', '20000.00', ['hire_date' => '2031-01-01']);

        foreach ([$outsider->id, self::MISSING_ID] as $employeeId) {
            $this->actAsHr()->putJson($this->computeUrl($run), ['employee_id' => $employeeId])
                ->assertUnprocessable()
                ->assertJsonPath('errors.employee_id.0', PayrollRunEditor::NOT_IN_RUN_MESSAGE);
        }

        $this->actAsHr()->putJson($this->computeUrl($run), ['employee_id' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('employee_id');
    }

    public function test_an_approved_or_cancelled_run_is_not_recomputed(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $approved = $this->approveRun($this->computeRun($this->createRegularRun($period)));
        $cancelled = PayrollRun::factory()->regular($this->createSecondPeriod())->cancelled()->create();

        foreach ([$approved, $cancelled] as $run) {
            $this->actAsHr()->putJson($this->computeUrl($run), ['employee_id' => $employee->id])->assertUnprocessable()->assertJsonValidationErrors('status');
            $this->actAsHr()->putJson($this->computeUrl($run))->assertUnprocessable()->assertJsonValidationErrors('status');
        }
    }

    public function test_adjustments_survive_a_whole_recompute(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));
        $run = $this->createRegularRun($period);
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/adjustments', ['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('HONORARIUM')->id, 'amount' => '1000.00', 'reason' => 'Bonus'])->assertCreated();

        foreach ([1, 2] as $attempt) {
            $this->actAsHr()->putJson($this->computeUrl($run))->assertOk();

            $this->assertSame('1000.00', $this->listItemAmounts($this->findLine($run, $employee))['HONORARIUM']);
            $this->assertSame(1, $run->adjustments()->count());
        }
    }

    public function test_c9_later_changes_do_not_move_an_approved_run(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));
        $run = $this->approveRun($this->computeRun($this->createRegularRun($period)));
        $before = $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/register')->assertOk()->json('payroll_register');
        $lineBefore = $this->findLine($run, $employee)->toArray();

        $this->findType('BASIC')->forceFill(['name' => 'Renamed basic'])->save();
        $this->changeRate($employee, '90000.00', '2030-09-02');
        $this->addHoliday('2030-09-10');

        $after = $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/register')->assertOk()->json('payroll_register');
        $this->assertSame($before['rows'], $after['rows']);
        $this->assertSame($before['totals'], $after['totals']);
        $this->assertSame($lineBefore, $this->findLine($run, $employee)->toArray());
    }

    public function test_c11_a_failure_while_storing_items_keeps_the_previous_lines_and_totals(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));
        $run = $this->computeRun($this->createRegularRun($period));
        $lineId = $this->findLine($run, $employee)->id;
        $itemIds = PayrollRunItem::orderBy('id')->pluck('id')->all();
        $grossBefore = $run->gross_pay;
        $this->changeRate($employee, '33000.00', '2030-09-02');
        PayrollRunItem::creating(function () {
            throw new RuntimeException('Simulated failure while storing an item.');
        });

        try {
            DB::transaction(fn () => (new PayrollRunBuilder($run))->computeAll($this->findPreparer()));
            $this->fail('The recompute should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated failure while storing an item.', $exception->getMessage());
        }

        $this->assertSame($lineId, $this->findLine($run->fresh(), $employee)->id);
        $this->assertSame($itemIds, PayrollRunItem::orderBy('id')->pluck('id')->all());
        $this->assertSame($grossBefore, $run->fresh()->gross_pay);
    }

    public function test_the_totals_follow_the_lines_after_each_recompute(): void
    {
        $period = $this->createPeriod();
        $first = $this->createPaidEmployee('monthly', '30000.00');
        $second = $this->createPaidEmployee('monthly', '20000.00');
        $run = $this->computeRun($this->createRegularRun($period));
        $firstLineId = $this->findLine($run, $first)->id;
        $secondGross = $this->findLine($run, $second)->gross_pay;
        $this->changeRate($second, '24000.00', '2030-09-02');

        $this->actAsHr()->putJson($this->computeUrl($run), ['employee_id' => $second->id])->assertOk();

        $run->refresh();
        $lines = $run->lines()->get();
        $this->assertSame(2, $run->employee_count);
        $this->assertSame($firstLineId, $this->findLine($run, $first)->id);
        $this->assertNotSame($secondGross, $this->findLine($run, $second)->gross_pay);
        foreach (PayrollRun::TOTAL_ATTRIBUTES as $attribute) {
            $this->assertSame(number_format((float) $lines->sum($attribute), 2, '.', ''), $run->{$attribute}, $attribute);
        }
    }
}
