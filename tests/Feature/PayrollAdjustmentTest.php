<?php

namespace Tests\Feature;

use App\Http\Requests\StorePayrollAdjustmentRequest;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\PayrollRunAdjustment;
use App\Support\PayrollRunEditor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollAdjustmentTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    /** @return array{PayrollRun, Employee} a computed run of one employee who worked every day */
    private function createComputedRun(): array
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));

        return [$this->computeRun($this->createRegularRun($this->createPeriod())), $employee];
    }

    private function adjustUrl(PayrollRun $run): string
    {
        return self::PAYROLL_RUNS_URL.'/'.$run->id.'/adjustments';
    }

    /** @return array<string, mixed> */
    private function buildPayload(Employee $employee, string $code = 'HONORARIUM', string $amount = '1000.00'): array
    {
        return ['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType($code)->id, 'amount' => $amount, 'reason' => 'Test'];
    }

    public function test_an_earning_adds_an_item_to_the_line(): void
    {
        [$run, $employee] = $this->createComputedRun();

        $response = $this->actAsHr()->postJson($this->adjustUrl($run), $this->buildPayload($employee))->assertCreated();

        $this->assertSame(self::ADJUSTMENT_KEYS, array_keys($response->json('adjustment')));
        $response->assertJsonPath('adjustment.amount', '1000.00')
            ->assertJsonPath('adjustment.pay_item_type.code', 'HONORARIUM')
            ->assertJsonPath('adjustment.employee.id', $employee->id)
            ->assertJsonPath('adjustment.created_by.id', $this->findPreparer()->id)
            ->assertJsonPath('adjustment.updated_by', null);
        $line = $this->findLine($run, $employee);
        $this->assertSame('1000.00', $this->listItemAmounts($line)['HONORARIUM']);
        $this->assertSame('16000.00', $line->gross_pay);
        $this->assertSame('16000.00', $run->fresh()->gross_pay);
    }

    public function test_a_deduction_lowers_the_net_pay(): void
    {
        [$run, $employee] = $this->createComputedRun();
        $netBefore = $this->findLine($run, $employee)->net_pay;

        $this->actAsHr()->postJson($this->adjustUrl($run), $this->buildPayload($employee, 'OTHER_DEDUCTION', '300.00'))->assertCreated();

        $line = $this->findLine($run, $employee);
        $this->assertSame('300.00', $this->listItemAmounts($line)['OTHER_DEDUCTION']);
        $this->assertSame('14012.55', $line->net_pay);
        $this->assertSame('14312.55', $netBefore);
    }

    public function test_a_system_pay_item_type_cannot_be_an_adjustment(): void
    {
        [$run, $employee] = $this->createComputedRun();

        $this->actAsHr()->postJson($this->adjustUrl($run), $this->buildPayload($employee, 'BASIC'))
            ->assertUnprocessable()
            ->assertJsonPath('errors.pay_item_type_id.0', StorePayrollAdjustmentRequest::SYSTEM_TYPE_MESSAGE);

        $this->assertSame(0, PayrollRunAdjustment::count());
    }

    public function test_the_fields_are_validated(): void
    {
        [$run, $employee] = $this->createComputedRun();
        $valid = $this->buildPayload($employee);
        $invalidCases = [
            'no body' => [[], ['employee_id', 'pay_item_type_id', 'amount', 'reason']],
            'zero amount' => [[...$valid, 'amount' => '0'], ['amount']],
            'negative amount' => [[...$valid, 'amount' => '-5.00'], ['amount']],
            'three decimals' => [[...$valid, 'amount' => '1.005'], ['amount']],
            'text amount' => [[...$valid, 'amount' => 'abc'], ['amount']],
            'no reason' => [[...$valid, 'reason' => ''], ['reason']],
            'long reason' => [[...$valid, 'reason' => str_repeat('a', 501)], ['reason']],
            'unknown employee' => [[...$valid, 'employee_id' => self::MISSING_ID], ['employee_id']],
            'unknown type' => [[...$valid, 'pay_item_type_id' => self::MISSING_ID], ['pay_item_type_id']],
        ];

        foreach ($invalidCases as $caseName => [$payload, $errorKeys]) {
            $this->actAsHr()->postJson($this->adjustUrl($run), $payload)->assertUnprocessable()->assertJsonValidationErrors($errorKeys);
        }

        $this->assertSame(0, PayrollRunAdjustment::count());
    }

    public function test_an_update_changes_the_amount_and_the_line(): void
    {
        [$run, $employee] = $this->createComputedRun();
        $adjustmentId = $this->actAsHr()->postJson($this->adjustUrl($run), $this->buildPayload($employee))->json('adjustment.id');
        $payload = ['pay_item_type_id' => $this->findType('HONORARIUM')->id, 'amount' => '2500.00', 'reason' => 'Raised'];

        $response = $this->actAsHr()->putJson(self::PAYROLL_ADJUSTMENTS_URL.'/'.$adjustmentId, $payload)->assertOk();

        $this->assertSame(self::ADJUSTMENT_KEYS, array_keys($response->json('adjustment')));
        $response->assertJsonPath('adjustment.amount', '2500.00')->assertJsonPath('adjustment.updated_by.id', $this->findPreparer()->id);
        $this->assertSame('2500.00', $this->listItemAmounts($this->findLine($run, $employee))['HONORARIUM']);
        $this->actAsHr()->putJson(self::PAYROLL_ADJUSTMENTS_URL.'/'.$adjustmentId, [])->assertUnprocessable()->assertJsonValidationErrors(['pay_item_type_id', 'amount', 'reason']);
        $this->actAsHr()->putJson(self::PAYROLL_ADJUSTMENTS_URL.'/'.self::MISSING_ID, $payload)->assertNotFound();
    }

    public function test_a_delete_removes_the_item_from_the_line(): void
    {
        [$run, $employee] = $this->createComputedRun();
        $adjustmentId = $this->actAsHr()->postJson($this->adjustUrl($run), $this->buildPayload($employee))->json('adjustment.id');

        $this->actAsHr()->deleteJson(self::PAYROLL_ADJUSTMENTS_URL.'/'.$adjustmentId)->assertNoContent();

        $this->assertArrayNotHasKey('HONORARIUM', $this->listItemAmounts($this->findLine($run, $employee)));
        $this->assertSame('15000.00', $run->fresh()->gross_pay);
        $this->actAsHr()->deleteJson(self::PAYROLL_ADJUSTMENTS_URL.'/'.$adjustmentId)->assertNotFound();
    }

    public function test_an_adjustment_before_the_compute_is_kept_for_it(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));
        $run = $this->createRegularRun($this->createPeriod());

        $this->actAsHr()->postJson($this->adjustUrl($run), $this->buildPayload($employee))->assertCreated();

        $this->assertSame(0, $run->lines()->count());
        $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/compute')->assertOk();
        $this->assertSame('1000.00', $this->listItemAmounts($this->findLine($run, $employee))['HONORARIUM']);
    }

    public function test_an_approved_or_cancelled_run_takes_no_adjustment_change(): void
    {
        [$run, $employee] = $this->createComputedRun();
        $adjustmentId = $this->actAsHr()->postJson($this->adjustUrl($run), $this->buildPayload($employee))->json('adjustment.id');
        $payload = ['pay_item_type_id' => $this->findType('HONORARIUM')->id, 'amount' => '1.00', 'reason' => 'Late'];

        foreach (['approved', 'cancelled'] as $status) {
            $run->forceFill(['status' => $status])->save();

            $this->actAsHr()->postJson($this->adjustUrl($run), $this->buildPayload($employee))->assertUnprocessable()->assertJsonPath('errors.status.0', PayrollRunEditor::NOT_EDITABLE_MESSAGE);
            $this->actAsHr()->putJson(self::PAYROLL_ADJUSTMENTS_URL.'/'.$adjustmentId, $payload)->assertUnprocessable()->assertJsonPath('errors.status.0', PayrollRunEditor::NOT_EDITABLE_MESSAGE);
            $this->actAsHr()->deleteJson(self::PAYROLL_ADJUSTMENTS_URL.'/'.$adjustmentId)->assertUnprocessable()->assertJsonPath('errors.status.0', PayrollRunEditor::NOT_EDITABLE_MESSAGE);
        }

        $this->assertSame('1000.00', PayrollRunAdjustment::findOrFail($adjustmentId)->amount);
    }

    public function test_an_employee_who_is_not_in_the_run_gets_no_adjustment(): void
    {
        [$run] = $this->createComputedRun();
        $stranger = $this->createPaidEmployee('monthly', '10000.00', ['hire_date' => '2031-01-01']);

        $this->actAsHr()->postJson($this->adjustUrl($run), $this->buildPayload($stranger))
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_id.0', PayrollRunEditor::NOT_IN_RUN_MESSAGE);
    }

    public function test_d15_an_excluded_employee_gets_no_new_adjustment(): void
    {
        [$run, $employee] = $this->createComputedRun();
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/exclusions', ['employee_id' => $employee->id, 'reason' => 'On hold'])->assertCreated();

        $this->actAsHr()->postJson($this->adjustUrl($run), $this->buildPayload($employee))
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_id.0', PayrollRunEditor::NOT_IN_RUN_MESSAGE);

        $this->assertSame(0, PayrollRunAdjustment::count());
    }

    public function test_d15_a_kept_adjustment_of_an_excluded_employee_can_be_edited_without_a_line(): void
    {
        [$run, $employee] = $this->createComputedRun();
        $adjustmentId = $this->actAsHr()->postJson($this->adjustUrl($run), $this->buildPayload($employee))->json('adjustment.id');
        $this->actAsHr()->postJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/exclusions', ['employee_id' => $employee->id, 'reason' => 'On hold'])->assertCreated();
        $payload = ['pay_item_type_id' => $this->findType('HONORARIUM')->id, 'amount' => '777.00', 'reason' => 'Edited while excluded'];

        $this->actAsHr()->putJson(self::PAYROLL_ADJUSTMENTS_URL.'/'.$adjustmentId, $payload)->assertOk()->assertJsonPath('adjustment.amount', '777.00');

        $this->assertSame(0, $run->lines()->count());
        $this->actAsHr()->deleteJson(self::PAYROLL_ADJUSTMENTS_URL.'/'.$adjustmentId)->assertNoContent();
        $this->assertSame(0, $run->lines()->count());
        $this->assertSame(0, PayrollRunAdjustment::count());
    }

    public function test_the_detail_lists_the_adjustments_of_the_run(): void
    {
        [$run, $employee] = $this->createComputedRun();
        $this->actAsHr()->postJson($this->adjustUrl($run), $this->buildPayload($employee))->assertCreated();
        $this->actAsHr()->postJson($this->adjustUrl($run), $this->buildPayload($employee, 'OTHER_DEDUCTION', '50.00'))->assertCreated();

        $adjustments = $this->actAsHr()->getJson(self::PAYROLL_RUNS_URL.'/'.$run->id)->assertOk()->json('payroll_run.adjustments');

        $this->assertSame(['HONORARIUM', 'OTHER_DEDUCTION'], array_column(array_column($adjustments, 'pay_item_type'), 'code'));
        $this->assertSame(self::ADJUSTMENT_KEYS, array_keys($adjustments[0]));
    }
}
