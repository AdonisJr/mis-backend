<?php

namespace Tests\Feature;

use App\Models\EmployeeAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollRunAuditTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    public function test_the_detail_and_the_register_each_write_one_row_without_an_employee(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $run = $this->computeRun($this->createRegularRun($this->createPeriod()));

        $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id)->assertOk();
        $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/register')->assertOk();

        $rows = EmployeeAuditLog::where('action', 'payroll_view')->orderBy('id')->get();
        $this->assertSame([['payroll_run:'.$run->id], ['payroll_register:'.$run->id]], $rows->map->changed_fields->all());
        $this->assertSame([null, null], $rows->pluck('employee_id')->all());
        $this->assertSame([$this->findPreparer()->id, $this->findPreparer()->id], $rows->pluck('actor_user_id')->all());
        $this->assertNotNull($rows->first()->ip_address);
        $this->assertNotContains((string) $employee->id, $rows->flatMap->changed_fields->all());
    }

    public function test_the_line_detail_writes_a_row_for_its_employee(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $run = $this->computeRun($this->createRegularRun($this->createPeriod()));
        $line = $this->findLine($run, $employee);

        $this->actAsHr()->getJson(self::PAYROLL_LINES_URL.'/'.$line->id)->assertOk();

        $row = EmployeeAuditLog::where('action', 'payroll_view')->sole();
        $this->assertSame($employee->id, $row->employee_id);
        $this->assertSame(['payroll_run_line:'.$line->id], $row->changed_fields);
    }

    public function test_the_action_routes_write_no_audit_row(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $period = $this->createPeriod();
        $runId = $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL, ['type' => 'regular', 'pay_period_id' => $period->id])->json('payroll_run.id');
        $runUrl = self::PAYROLL_RUNS_URL.'/'.$runId;

        $this->actAsHr()->putJson($runUrl.'/compute')->assertOk();
        $adjustmentId = $this->actAsHr()->postJson($runUrl.'/adjustments', ['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('HONORARIUM')->id, 'amount' => '10.00', 'reason' => 'Test'])->json('adjustment.id');
        $this->actAsHr()->putJson(self::PAYROLL_ADJUSTMENTS_URL.'/'.$adjustmentId, ['pay_item_type_id' => $this->findType('HONORARIUM')->id, 'amount' => '20.00', 'reason' => 'Test'])->assertOk();
        $this->actAsHr()->deleteJson(self::PAYROLL_ADJUSTMENTS_URL.'/'.$adjustmentId)->assertNoContent();
        $this->actAsHr()->postJson($runUrl.'/exclusions', ['employee_id' => $employee->id, 'reason' => 'Test'])->assertCreated();
        $this->actAsAdmin()->putJson($runUrl.'/approve')->assertUnprocessable();
        $this->actAsHr()->putJson($runUrl.'/cancel', ['reason' => 'Test'])->assertOk();
        $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL)->assertOk();

        $this->assertSame(0, EmployeeAuditLog::count());
    }
}
