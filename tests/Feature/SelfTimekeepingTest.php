<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Models\PayPeriod;
use App\Models\TimeCorrection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithSelfService;
use Tests\TestCase;

class SelfTimekeepingTest extends TestCase
{
    use InteractsWithSelfService;
    use RefreshDatabase;

    private User $employeeUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employeeUser = $this->createSelfServiceUser();
    }

    public function test_dtr_lists_the_callers_own_records_for_a_range(): void
    {
        $this->logTap($this->employeeUser->employee, '2030-09-03 07:30:00');
        $this->logTap($this->employeeUser->employee, '2030-09-03 16:30:00');
        $otherEmployee = $this->createScheduledEmployee();
        $this->logTap($otherEmployee, '2030-09-03 07:00:00');

        $dtrResponse = $this->actAsUser($this->employeeUser)->getJson(self::ME_URL.'/dtr?date_from=2030-09-03&date_to=2030-09-04')->assertOk();

        $this->assertSame(['pay_period', 'dates', 'employee', 'records'], array_keys($dtrResponse->json()));
        $this->assertSame(['2030-09-03', '2030-09-04'], $dtrResponse->json('dates'));
        $this->assertSame($this->employeeUser->employee->id, $dtrResponse->json('employee.id'));
        $this->assertNull($dtrResponse->json('pay_period'));
        $this->assertSame(self::DAILY_RECORD_KEYS, array_keys($dtrResponse->json('records.0')));
        $this->assertNotNull($dtrResponse->json('records.0.first_in'));
        $period = $this->createPeriod();
        $this->actAsUser($this->employeeUser)->getJson(self::ME_URL.'/dtr?pay_period_id='.$period->id)->assertOk()->assertJsonPath('pay_period.id', $period->id);
    }

    public function test_dtr_range_over_31_days_is_422(): void
    {
        $this->actAsUser($this->employeeUser)->getJson(self::ME_URL.'/dtr?date_from=2030-09-01&date_to=2030-10-02')
            ->assertUnprocessable()
            ->assertJsonPath('errors.date_to.0', 'The date range cannot be longer than 31 days.');
        $this->actAsUser($this->employeeUser)->getJson(self::ME_URL.'/dtr')->assertUnprocessable();
    }

    public function test_time_correction_is_filed_by_the_caller_for_the_caller(): void
    {
        $createResponse = $this->actAsUser($this->employeeUser)
            ->postJson(self::ME_URL.'/time-corrections', ['date' => '2030-09-03', 'time_in' => '07:30', 'time_out' => '16:30', 'reason' => 'Forgot to tap'])
            ->assertCreated();

        $correction = $createResponse->json('time_correction');
        $this->assertSame(self::CORRECTION_DETAIL_KEYS, array_keys($correction));
        $this->assertSame([$this->employeeUser->employee->id, 'pending', $this->employeeUser->id, false], [$correction['employee']['id'], $correction['status'], $correction['requested_by']['id'], $correction['can_decide']]);
    }

    public function test_time_correction_ignores_posted_employee_id(): void
    {
        $otherEmployee = $this->createScheduledEmployee();

        $this->actAsUser($this->employeeUser)
            ->postJson(self::ME_URL.'/time-corrections', ['employee_id' => $otherEmployee->id, 'date' => '2030-09-03', 'time_in' => '07:30', 'reason' => 'Forgot to tap'])
            ->assertCreated()
            ->assertJsonPath('time_correction.employee.id', $this->employeeUser->employee->id);

        $this->assertSame(0, TimeCorrection::where('employee_id', $otherEmployee->id)->count());
        $this->actAsUser($this->employeeUser)->postJson(self::ME_URL.'/time-corrections', ['date' => '2030-09-04', 'reason' => 'No time given'])->assertUnprocessable()->assertJsonValidationErrors('time_in');
    }

    public function test_overtime_is_filed_for_the_caller(): void
    {
        $otherEmployee = $this->createScheduledEmployee();

        $createResponse = $this->actAsUser($this->employeeUser)
            ->postJson(self::ME_URL.'/overtime-requests', ['employee_id' => $otherEmployee->id, 'date' => '2030-09-03', 'hours' => '1.5', 'reason' => 'Inventory'])
            ->assertCreated();

        $this->assertSame(self::OVERTIME_DETAIL_KEYS, array_keys($createResponse->json('overtime_request')));
        $this->assertSame([$this->employeeUser->employee->id, '1.50', $this->employeeUser->id], [
            $createResponse->json('overtime_request.employee.id'), $createResponse->json('overtime_request.hours'), $createResponse->json('overtime_request.requested_by.id'),
        ]);
        $this->actAsUser($this->employeeUser)->postJson(self::ME_URL.'/overtime-requests', ['date' => '2030-09-03', 'hours' => '0', 'reason' => 'Inventory'])->assertUnprocessable()->assertJsonValidationErrors('hours');
    }

    public function test_own_lists_show_only_the_callers_rows_newest_date_first(): void
    {
        $ownEmployeeId = $this->employeeUser->employee->id;
        $olderCorrection = TimeCorrection::factory()->create(['employee_id' => $ownEmployeeId, 'date' => '2030-09-02']);
        $newerCorrection = TimeCorrection::factory()->create(['employee_id' => $ownEmployeeId, 'date' => '2030-09-05']);
        TimeCorrection::factory()->create();
        $ownOvertime = OvertimeRequest::factory()->create(['employee_id' => $ownEmployeeId]);
        OvertimeRequest::factory()->create();

        $correctionResponse = $this->actAsUser($this->employeeUser)->getJson(self::ME_URL.'/time-corrections')->assertOk();
        $overtimeResponse = $this->actAsUser($this->employeeUser)->getJson(self::ME_URL.'/overtime-requests')->assertOk();

        $this->assertSame([$newerCorrection->id, $olderCorrection->id], $correctionResponse->json('time_corrections.*.id'));
        $this->assertSame([$ownOvertime->id], $overtimeResponse->json('overtime_requests.*.id'));
        $this->assertSame(self::PAGE_META_KEYS, array_keys($correctionResponse->json('meta')));
    }

    public function test_a_locked_date_is_422(): void
    {
        $this->createPeriod(PayPeriod::STATUS_IN_PAYROLL);

        $this->actAsUser($this->employeeUser)->postJson(self::ME_URL.'/time-corrections', ['date' => '2030-09-03', 'time_in' => '07:30', 'reason' => 'Late filing'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => Employee::TIMEKEEPING_LOCKED_MESSAGE]);
        $this->actAsUser($this->employeeUser)->postJson(self::ME_URL.'/overtime-requests', ['date' => '2030-09-03', 'hours' => '1', 'reason' => 'Late filing'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => Employee::TIMEKEEPING_LOCKED_MESSAGE]);
        $this->assertSame(0, TimeCorrection::count() + OvertimeRequest::count());
    }
}
