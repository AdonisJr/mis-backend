<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Support\PayrollRunEditor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollRunExclusionTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    /** @return array{PayrollRun, Employee, Employee} a computed run of two employees */
    private function createRunOfTwo(): array
    {
        $first = $this->createPaidEmployee('monthly', '30000.00');
        $second = $this->createPaidEmployee('monthly', '20000.00');
        $run = $this->computeRun($this->createRegularRun($this->createPeriod()));

        return [$run, $first, $second];
    }

    private function excludeViaApi(PayrollRun $run, Employee $employee): int
    {
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/exclusions', ['employee_id' => $employee->id, 'reason' => 'On hold'])->assertCreated();

        return (int) $run->members()->where('employee_id', $employee->id)->value('id');
    }

    public function test_an_exclusion_removes_the_line_and_the_totals_follow(): void
    {
        [$run, $first, $second] = $this->createRunOfTwo();

        $response = $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/exclusions', ['employee_id' => $second->id, 'reason' => 'On hold'])->assertCreated();

        $this->assertSame(self::RUN_KEYS, array_keys($response->json('payroll_run')));
        $response->assertJsonPath('payroll_run.totals.employee_count', 1);
        $this->assertSame([$first->id], $run->lines()->pluck('employee_id')->all());
        $this->assertSame($run->fresh()->gross_pay, $this->findLine($run, $first)->gross_pay);
        $detail = $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id)->assertOk();
        $this->assertSame([$second->id], array_column(array_column($detail->json('payroll_run.exclusions'), 'employee'), 'id'));
        $this->assertSame('On hold', $detail->json('payroll_run.exclusions.0.reason'));
        $this->assertSame([$first->id], array_column($detail->json('payroll_run.employees'), 'id'));
    }

    public function test_the_reason_and_the_employee_are_required(): void
    {
        [$run, $first] = $this->createRunOfTwo();
        $invalidCases = [
            'no body' => [[], ['employee_id', 'reason']],
            'no reason' => [['employee_id' => $first->id], ['reason']],
            'long reason' => [['employee_id' => $first->id, 'reason' => str_repeat('a', 501)], ['reason']],
            'unknown employee' => [['employee_id' => self::MISSING_ID, 'reason' => 'x'], ['employee_id']],
            'text employee' => [['employee_id' => 'abc', 'reason' => 'x'], ['employee_id']],
        ];

        foreach ($invalidCases as $caseName => [$payload, $errorKeys]) {
            $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/exclusions', $payload)->assertUnprocessable()->assertJsonValidationErrors($errorKeys);
        }

        $this->assertSame(2, $run->lines()->count());
    }

    public function test_excluding_the_same_employee_twice_or_a_stranger_is_refused(): void
    {
        [$run, $first] = $this->createRunOfTwo();
        $stranger = $this->createPaidEmployee('monthly', '10000.00', ['hire_date' => '2031-01-01']);
        $this->excludeViaApi($run, $first);

        foreach ([$first, $stranger] as $employee) {
            $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/exclusions', ['employee_id' => $employee->id, 'reason' => 'Again'])
                ->assertUnprocessable()
                ->assertJsonPath('errors.employee_id.0', PayrollRunEditor::NOT_IN_RUN_MESSAGE);
        }
    }

    public function test_deleting_an_exclusion_brings_the_employee_back_with_a_fresh_line(): void
    {
        [$run, $first, $second] = $this->createRunOfTwo();
        $memberId = $this->excludeViaApi($run, $second);

        $this->actAsHr()->deleteJson(self::PAYROLL_EXCLUSIONS_URL.'/'.$memberId)->assertNoContent();

        $this->assertSame(2, $run->lines()->count());
        $this->assertSame(2, $run->fresh()->employee_count);
        $this->assertSame(0, $run->members()->count());
        $this->actAsHr()->deleteJson(self::PAYROLL_EXCLUSIONS_URL.'/'.$memberId)->assertNotFound();
        $this->actAsHr()->deleteJson(self::PAYROLL_EXCLUSIONS_URL.'/'.self::MISSING_ID)->assertNotFound();
    }

    public function test_an_exclusion_survives_a_whole_recompute(): void
    {
        [$run, $first, $second] = $this->createRunOfTwo();
        $this->excludeViaApi($run, $second);

        $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/compute')->assertOk()->assertJsonPath('payroll_run.totals.employee_count', 1);

        $this->assertSame([$first->id], $run->lines()->pluck('employee_id')->all());
        $this->assertSame(1, $run->members()->where('is_excluded', true)->count());
    }
}
