<?php

namespace Tests\Feature;

use App\Http\Requests\StoreLeaveRequestRequest;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\WorkSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\TestCase;

class LeavePerOccurrenceTest extends TestCase
{
    use InteractsWithLeave;
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employee = $this->createScheduledEmployee(['sex' => 'female']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildFilingPayload(LeaveType $leaveType, string $startDate, string $endDate, array $overrides = []): array
    {
        return ['employee_id' => $this->employee->id, 'leave_type_id' => $leaveType->id, 'start_date' => $startDate, 'end_date' => $endDate, 'reason' => 'Statutory leave', ...$overrides];
    }

    public function test_maternity_leave_needs_no_balance_and_shows_on_the_daily_records(): void
    {
        $maternityType = LeaveType::where('code', 'ML')->firstOrFail();

        $leaveRequestId = $this->fileLeave($this->buildFilingPayload($maternityType, '2030-09-09', '2030-09-11'))->assertCreated()->assertJsonPath('leave_request.days', '3.00')->json('leave_request.id');
        $this->approveLeave($leaveRequestId)->assertOk()->assertJsonPath('leave_request.status', 'approved');

        $this->assertSame([0, 0], [LeaveBalance::count(), LeaveBalanceEntry::count()]);

        foreach (['2030-09-09', '2030-09-10', '2030-09-11'] as $leaveDate) {
            $this->assertSame('on_leave', $this->readRecord($this->employee, $leaveDate)['status'], $leaveDate);
        }

        $this->assertSame('absent', $this->readRecord($this->employee, '2030-09-12')['status']);
    }

    public function test_a_request_over_the_per_request_limit_is_refused_at_filing(): void
    {
        $limitedType = LeaveType::factory()->perRequest('3.00')->create();

        $this->fileLeave($this->buildFilingPayload($limitedType, '2030-09-23', '2030-09-26'))->assertUnprocessable()
            ->assertJsonValidationErrors(['end_date' => 'This leave type allows at most 3.00 day(s) per request.']);
        $this->fileLeave($this->buildFilingPayload($limitedType, '2030-09-23', '2030-09-25'))->assertCreated();
        $this->assertSame(0, LeaveBalance::count());
    }

    public function test_a_schedule_change_that_pushes_the_days_over_the_limit_fails_the_approval(): void
    {
        $limitedType = LeaveType::factory()->perRequest('3.00')->create();
        $leaveRequestId = $this->fileLeave($this->buildFilingPayload($limitedType, '2030-09-26', '2030-09-30'))->assertCreated()->assertJsonPath('leave_request.days', '3.00')->json('leave_request.id');
        $sixDaySchedule = WorkSchedule::factory()->create();
        $sixDaySchedule->days()->create(['weekday' => 6, 'start_time' => '08:00:00', 'end_time' => '12:00:00']);
        $this->employee->workScheduleAssignments()->create(['work_schedule_id' => $sixDaySchedule->id, 'effective_from' => '2030-09-21']);

        $this->approveLeave($leaveRequestId)->assertUnprocessable()->assertExactJson(['message' => sprintf(StoreLeaveRequestRequest::MAX_DAYS_MESSAGE, '3.00')]);

        $this->assertSame('pending', LeaveRequest::find($leaveRequestId)->status);
        $this->assertSame(0, LeaveBalance::count());
    }

    public function test_cancelling_an_approved_per_occurrence_request_credits_nothing(): void
    {
        $limitedType = LeaveType::factory()->perRequest('3.00')->create();
        $leaveRequestId = $this->fileLeave($this->buildFilingPayload($limitedType, '2030-09-26', '2030-09-27'))->assertCreated()->json('leave_request.id');
        $this->approveLeave($leaveRequestId)->assertOk();

        $cancelResponse = $this->actAsHr()->putJson(self::LEAVE_REQUESTS_URL.'/'.$leaveRequestId.'/cancel')->assertOk();

        $this->assertSame(['cancelled', 'cancel', 'approved'], [
            $cancelResponse->json('leave_request.status'), $cancelResponse->json('leave_request.events.2.action'), $cancelResponse->json('leave_request.events.2.from_status'),
        ]);
        $this->assertStringContainsString('"payload":{"credited":{}}', $cancelResponse->getContent());
        $this->assertSame([0, 0], [LeaveBalance::count(), LeaveBalanceEntry::count()]);
    }
}
