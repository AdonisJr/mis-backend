<?php

namespace Tests\Feature;

use App\Http\Requests\StoreLeaveRequestRequest;
use App\Models\Employee;
use App\Models\EmployeeDailyRecord;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\TestCase;

class LeaveHalfDayTest extends TestCase
{
    use InteractsWithLeave;
    use RefreshDatabase;

    private Employee $employee;

    private LeaveType $leaveType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employee = $this->createScheduledEmployee();
        $this->leaveType = $this->createLeaveType();
        $this->prepareBalance($this->employee, $this->leaveType)->create();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildFilingPayload(array $overrides = []): array
    {
        return ['employee_id' => $this->employee->id, 'leave_type_id' => $this->leaveType->id, 'start_date' => '2030-09-23', 'end_date' => '2030-09-23', 'half_day_portion' => 'am', 'reason' => 'Clinic visit', ...$overrides];
    }

    private function approveHalfDay(string $date, string $portion): void
    {
        $leaveRequestId = $this->fileLeave($this->buildFilingPayload(['start_date' => $date, 'end_date' => $date, 'half_day_portion' => $portion]))->assertCreated()->json('leave_request.id');
        $this->approveLeave($leaveRequestId)->assertOk();
    }

    public function test_a_half_day_counts_half_a_day_and_approval_debits_it(): void
    {
        $createResponse = $this->fileLeave($this->buildFilingPayload())->assertCreated();

        $this->assertSame(['0.50', 'am'], [$createResponse->json('leave_request.days'), $createResponse->json('leave_request.half_day_portion')]);
        $this->approveLeave($createResponse->json('leave_request.id'))->assertOk();

        $balance = LeaveBalance::where('employee_id', $this->employee->id)->where('year', 2030)->first();
        $this->assertSame(['0.50', '9.50'], [$balance->used, (string) $balance->findAvailable()]);
        $this->assertDatabaseHas('leave_balance_entries', ['leave_balance_id' => $balance->id, 'entry_type' => 'request_debit', 'amount' => '-0.50']);
    }

    public function test_a_half_day_on_a_range_is_refused(): void
    {
        $this->fileLeave($this->buildFilingPayload(['end_date' => '2030-09-24']))->assertUnprocessable()
            ->assertJsonValidationErrors(['half_day_portion' => StoreLeaveRequestRequest::HALF_DAY_RANGE_MESSAGE]);
    }

    public function test_a_type_without_half_days_refuses_a_portion(): void
    {
        $this->leaveType->forceFill(['is_half_day_allowed' => false])->save();

        $this->fileLeave($this->buildFilingPayload())->assertUnprocessable()
            ->assertJsonValidationErrors(['half_day_portion' => StoreLeaveRequestRequest::HALF_DAY_NOT_ALLOWED_MESSAGE]);
    }

    public function test_a_half_day_on_a_rest_day_covers_no_working_day(): void
    {
        $this->fileLeave($this->buildFilingPayload(['start_date' => '2030-09-21', 'end_date' => '2030-09-21']))->assertUnprocessable()
            ->assertJsonValidationErrors(['start_date' => StoreLeaveRequestRequest::ZERO_DAYS_MESSAGE]);
    }

    public function test_half_day_leave_keeps_the_present_status_skips_late_or_undertime_and_counts_half_in_the_summary(): void
    {
        $period = $this->createPeriod();
        $summaryUrl = self::HR_URL.'/pay-periods/'.$period->id.'/timekeeping-summary';
        $this->approveHalfDay('2030-09-09', 'am');
        $this->logTap($this->employee, '2030-09-09 12:30:00');
        $this->logTap($this->employee, '2030-09-09 16:30:00');

        $morningRecord = $this->readRecord($this->employee, '2030-09-09');
        $firstSummary = $this->actAsHr()->getJson($summaryUrl)->assertOk()->json('rows.0');

        $this->assertSame(['present', 0], [$morningRecord['status'], $morningRecord['late_minutes']]);
        $this->assertArrayNotHasKey('is_half_day_leave', $morningRecord);
        $this->assertTrue(EmployeeDailyRecord::where('employee_id', $this->employee->id)->whereDate('date', '2030-09-09')->first()->is_half_day_leave);
        $this->assertSame(0.5, $firstSummary['on_leave_days']);

        $this->approveHalfDay('2030-09-10', 'pm');
        $this->logTap($this->employee, '2030-09-10 07:30:00');
        $this->logTap($this->employee, '2030-09-10 12:00:00');

        $afternoonRecord = $this->readRecord($this->employee, '2030-09-10');
        $secondSummary = $this->actAsHr()->getJson($summaryUrl)->assertOk()->json('rows.0');

        $this->assertSame(['present', 0], [$afternoonRecord['status'], $afternoonRecord['undertime_minutes']]);
        $this->assertSame(1, $secondSummary['on_leave_days']);
    }
}
