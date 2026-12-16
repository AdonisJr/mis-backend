<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OvertimeRequest;
use App\Models\PayPeriod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\TestCase;

class LeaveDailyRecordTest extends TestCase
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

    private function fileAndApprove(string $startDate, string $endDate, ?LeaveType $leaveType = null): int
    {
        $leaveRequestId = $this->fileLeave([
            'employee_id' => $this->employee->id,
            'leave_type_id' => ($leaveType ?? $this->leaveType)->id,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'reason' => 'Family matter',
        ])->assertCreated()->json('leave_request.id');
        $this->approveLeave($leaveRequestId)->assertOk();

        return $leaveRequestId;
    }

    public function test_approved_paid_leave_makes_on_leave_days_with_no_late_undertime_overtime_or_missing_out(): void
    {
        $this->fileAndApprove('2030-09-09', '2030-09-11');
        OvertimeRequest::factory()->approved()->create(['employee_id' => $this->employee->id, 'date' => '2030-09-10', 'hours' => '1.00']);
        $this->logTap($this->employee, '2030-09-09 07:50:00');
        $this->logTap($this->employee, '2030-09-10 07:30:00');
        $this->logTap($this->employee, '2030-09-10 18:30:00');

        foreach (['2030-09-09', '2030-09-10', '2030-09-11'] as $leaveDate) {
            $record = $this->readRecord($this->employee, $leaveDate);
            $this->assertSame(['on_leave', 0, 0, 0, false, false], [
                $record['status'], $record['late_minutes'], $record['undertime_minutes'], $record['overtime_minutes'], $record['is_missing_out'], $record['is_early_in'],
            ], $leaveDate);
        }

        $this->assertNotNull($this->readRecord($this->employee, '2030-09-09')['first_in']);
        $this->assertSame('18:30:00', $this->readRecord($this->employee, '2030-09-10')['last_out']);
    }

    public function test_a_holiday_declared_after_approval_wins_over_leave_and_the_ledger_stays(): void
    {
        $this->fileAndApprove('2030-09-06', '2030-09-09');
        Holiday::factory()->create(['date' => '2030-09-06', 'type' => Holiday::TYPE_REGULAR]);

        $statuses = array_map(fn (string $date) => $this->readRecord($this->employee, $date)['status'], ['2030-09-06', '2030-09-07', '2030-09-08', '2030-09-09']);

        $this->assertSame(['holiday', 'rest_day', 'rest_day', 'on_leave'], $statuses);
        $this->assertSame('2.00', LeaveBalance::where('employee_id', $this->employee->id)->value('used'));
    }

    public function test_approved_unpaid_leave_stays_an_absence(): void
    {
        $this->fileAndApprove('2030-09-09', '2030-09-09', $this->createLeaveType(['is_paid' => false]));

        $this->assertSame('absent', $this->readRecord($this->employee, '2030-09-09')['status']);
    }

    public function test_pending_rejected_and_cancelled_leave_change_nothing(): void
    {
        $baseFields = ['employee_id' => $this->employee->id, 'leave_type_id' => $this->leaveType->id, 'requested_by_user_id' => User::factory()->hr()->create()->id];
        LeaveRequest::factory()->create([...$baseFields, 'start_date' => '2030-09-09', 'end_date' => '2030-09-09']);
        LeaveRequest::factory()->rejected()->create([...$baseFields, 'start_date' => '2030-09-10', 'end_date' => '2030-09-10']);
        LeaveRequest::factory()->cancelled()->create([...$baseFields, 'start_date' => '2030-09-11', 'end_date' => '2030-09-11']);

        foreach (['2030-09-09', '2030-09-10', '2030-09-11'] as $leaveDate) {
            $this->assertSame('absent', $this->readRecord($this->employee, $leaveDate)['status'], $leaveDate);
        }
    }

    public function test_the_summary_counts_leave_days_and_a_period_in_payroll_keeps_its_records(): void
    {
        $period = $this->createPeriod();
        $summaryUrl = self::HR_URL.'/pay-periods/'.$period->id.'/timekeeping-summary';
        $this->fileAndApprove('2030-09-09', '2030-09-11');

        $openSummary = $this->actAsHr()->getJson($summaryUrl)->assertOk()->json('rows.0');

        $this->assertSame(3, $openSummary['on_leave_days']);
        $period->forceFill(['status' => PayPeriod::STATUS_IN_PAYROLL])->save();
        Holiday::factory()->create(['date' => '2030-09-10', 'type' => Holiday::TYPE_REGULAR]);

        $lockedSummary = $this->actAsHr()->getJson($summaryUrl)->assertOk()->json('rows.0');

        $this->assertSame([3, true], [$lockedSummary['on_leave_days'], $lockedSummary['is_locked']]);
        $this->assertSame('on_leave', $this->readRecord($this->employee, '2030-09-10')['status']);
    }
}
