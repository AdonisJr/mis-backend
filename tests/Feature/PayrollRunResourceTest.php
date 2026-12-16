<?php

namespace Tests\Feature;

use App\Models\PayPeriod;
use App\Models\PayrollRun;
use App\Models\PaySchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollRunResourceTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function createPeriodOfMonth(int $month): PayPeriod
    {
        $start = sprintf('2031-%02d-01', $month);

        return PayPeriod::factory()->create([
            'pay_schedule_id' => PaySchedule::findDefault()->id, 'start_date' => $start, 'end_date' => sprintf('2031-%02d-15', $month), 'pay_date' => sprintf('2031-%02d-15', $month), 'cutoff_index' => 1,
        ]);
    }

    /** @param list<string> $expectedKeys */
    private function assertKeys(array $expectedKeys, array $actual): void
    {
        $this->assertSame($expectedKeys, array_keys($actual));
    }

    public function test_the_run_detail_and_line_detail_have_exactly_the_documented_keys(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));
        $run = $this->computeRun($this->createRegularRun($this->createPeriod()));
        $line = $this->findLine($run, $employee);

        $detail = $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id)->assertOk()->json('payroll_run');
        $lineDetail = $this->actAsHr()->getJson(self::PAYROLL_LINES_URL.'/'.$line->id)->assertOk()->json('payroll_run_line');

        $this->assertKeys(self::RUN_DETAIL_KEYS, $detail);
        $this->assertKeys(self::RUN_PERIOD_KEYS, $detail['pay_period']);
        $this->assertKeys(['employee_count', ...self::MONEY_KEYS], $detail['totals']);
        $this->assertKeys(self::RUN_LINE_KEYS, $detail['lines'][0]);
        $this->assertKeys(self::PAYROLL_EMPLOYEE_KEYS, $detail['lines'][0]['employee']);
        $this->assertKeys(self::PAYROLL_EMPLOYEE_KEYS, $detail['employees'][0]);
        $this->assertKeys(self::RUN_LINE_DETAIL_KEYS, $lineDetail);
        $this->assertKeys(self::RUN_LINE_TIMEKEEPING_KEYS, $lineDetail['timekeeping']);
        $this->assertKeys(['id', 'run_number', 'type', 'status', 'pay_date', 'as_of'], $lineDetail['payroll_run']);
        $this->assertSame('semi_monthly', $lineDetail['pay_frequency']);
        $this->assertSame('30000.00', $lineDetail['rate']);
        $this->assertSame(261, $lineDetail['factor']);
        $this->assertSame('1379.3103', $lineDetail['daily_rate']);
        $this->assertSame('172.4138', $lineDetail['hourly_rate']);
        $this->assertSame(['sss' => 'second', 'philhealth' => 'second', 'pagibig' => 'second'], $lineDetail['contribution_timings']);
    }

    public function test_the_items_exclusions_missing_employees_and_adjustments_have_the_documented_keys(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $other = $this->createPaidEmployee('monthly', '20000.00');
        $run = $this->createRegularRun($this->createPeriod());
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/adjustments', ['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('HONORARIUM')->id, 'amount' => '10.00', 'reason' => 'Test'])->assertCreated();
        $this->computeRun($run);
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/exclusions', ['employee_id' => $other->id, 'reason' => 'On hold'])->assertCreated();
        $line = $this->findLine($run, $employee);

        $detail = $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id)->assertOk()->json('payroll_run');
        $lineDetail = $this->actAsHr()->getJson(self::PAYROLL_LINES_URL.'/'.$line->id)->assertOk()->json('payroll_run_line');

        foreach ($lineDetail['items'] as $item) {
            $this->assertKeys(self::RUN_ITEM_KEYS, $item);
        }

        $this->assertKeys(self::ADJUSTMENT_KEYS, $detail['adjustments'][0]);
        $this->assertKeys(['id', 'employee', 'reason', 'created_by'], $detail['exclusions'][0]);
        $this->assertKeys(self::PAYROLL_EMPLOYEE_KEYS, $detail['exclusions'][0]['employee']);
        $this->assertKeys(['id', 'name'], $detail['exclusions'][0]['created_by']);
        $this->assertSame('earning', $lineDetail['items'][0]['kind']);
        $this->assertContains('HONORARIUM', array_column($lineDetail['items'], 'code'));
    }

    public function test_the_can_flags_follow_the_user_and_the_status(): void
    {
        $this->createPaidEmployee('monthly', '30000.00');
        $run = $this->computeRun($this->createRegularRun($this->createPeriod()));
        $url = self::PAYROLL_RUNS_URL.'/'.$run->id;
        $flags = ['is_preparer', 'can_recompute', 'can_edit', 'can_approve', 'can_cancel'];
        $expectations = [
            'hr preparer, computed' => [fn () => $this->actAsHr(), [true, true, true, false, true]],
            'admin who did not prepare, computed' => [fn () => $this->actAsAdmin(), [false, true, true, true, true]],
        ];

        foreach ($expectations as $caseName => [$actAs, $expected]) {
            $payload = $actAs()->getJson($url)->assertOk()->json('payroll_run');

            $this->assertSame($expected, array_map(fn (string $flag) => $payload[$flag], $flags), $caseName);
        }

        $run->addPreparer(User::where('email', 'acting@admin.test')->firstOrFail());
        $this->assertFalse($this->actAsAdmin()->getJson($url)->json('payroll_run.can_approve'));
        $run->lines()->update(['is_blocked' => true]);
        $this->assertSame(1, $this->actAsHr()->getJson($url)->json('payroll_run.blocked_line_count'));
        $run->forceFill(['status' => 'approved'])->save();
        $closed = $this->actAsAdmin()->getJson($url)->json('payroll_run');
        $this->assertSame([false, false, false], [$closed['can_recompute'], $closed['can_edit'], $closed['can_cancel']]);
        $this->assertFalse($closed['can_approve']);
    }

    public function test_the_list_runs_the_same_queries_whatever_the_number_of_rows(): void
    {
        $countQueries = function (): int {
            $this->actAsHr();
            $queries = 0;
            DB::listen(function ($query) use (&$queries) {
                $queries += str_contains($query->sql, 'personal_access_tokens') ? 0 : 1;
            });
            $this->getJson(self::PAYROLL_RUNS_URL)->assertOk();

            return $queries;
        };
        foreach ([1, 2] as $month) {
            PayrollRun::factory()->regular($this->createPeriodOfMonth($month))->computed()->create()->addPreparer($this->findPreparer());
        }
        $fewQueries = $countQueries();
        foreach ([3, 4, 5, 6, 7, 8] as $month) {
            PayrollRun::factory()->regular($this->createPeriodOfMonth($month))->computed()->create()->addPreparer($this->findPreparer());
        }
        PayrollRun::factory()->count(3)->create();

        $manyQueries = $countQueries();

        $this->assertSame($fewQueries, $manyQueries);
        $this->assertCount(11, $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL)->json('payroll_runs'));
    }
}
