<?php

namespace Tests\Feature;

use App\Http\Controllers\LeaveRequestDecisionController;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayPeriod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\TestCase;

class LeaveCancelTest extends TestCase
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
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildFilingPayload(array $overrides = []): array
    {
        return ['employee_id' => $this->employee->id, 'leave_type_id' => $this->leaveType->id, 'start_date' => '2030-09-23', 'end_date' => '2030-09-25', 'reason' => 'Family matter', ...$overrides];
    }

    private function cancelLeave(int $leaveRequestId): TestResponse
    {
        return $this->actAsHr()->putJson(self::LEAVE_REQUESTS_URL.'/'.$leaveRequestId.'/cancel');
    }

    /** @param array<string, mixed> $overrides */
    private function createRequestRow(string $state, array $overrides): LeaveRequest
    {
        $unpaidType = $this->createLeaveType(['is_paid' => false]);

        $factory = $state === LeaveRequest::STATUS_PENDING ? LeaveRequest::factory() : LeaveRequest::factory()->{$state}();

        return $factory->create([
            'employee_id' => $this->employee->id,
            'leave_type_id' => $unpaidType->id,
            'requested_by_user_id' => User::factory()->hr()->create()->id,
            ...$overrides,
        ]);
    }

    public function test_a_pending_request_is_cancelled_and_its_reservation_released(): void
    {
        $balance = $this->prepareBalance($this->employee, $this->leaveType)->create();
        $leaveRequestId = $this->fileLeave($this->buildFilingPayload())->assertCreated()->json('leave_request.id');
        $this->actAsHr()->getJson(self::LEAVE_BALANCES_URL.'/'.$balance->id)->assertJsonPath('leave_balance.pending', '3.00');

        $cancelResponse = $this->cancelLeave($leaveRequestId)->assertOk();

        $leaveRequest = $cancelResponse->json('leave_request');
        $this->assertSame(['cancelled', false, true], [$leaveRequest['status'], $leaveRequest['can_cancel'], $leaveRequest['cancelled_by'] !== null && $leaveRequest['cancelled_at'] !== null]);
        $this->assertSame(['create', 'cancel'], array_column($leaveRequest['events'], 'action'));
        $this->assertSame(['pending', 'cancelled', []], [$leaveRequest['events'][1]['from_status'], $leaveRequest['events'][1]['to_status'], $leaveRequest['events'][1]['payload']['credited'] ?? 'missing']);
        $this->assertSame(0, LeaveBalanceEntry::count());
        $this->actAsHr()->getJson(self::LEAVE_BALANCES_URL.'/'.$balance->id)->assertJsonPath('leave_balance.pending', '0.00');
    }

    public function test_an_approved_year_crossing_request_credits_each_years_debit_back(): void
    {
        $this->prepareBalance($this->employee, $this->leaveType)->create(['year' => 2030]);
        $this->prepareBalance($this->employee, $this->leaveType)->create(['year' => 2031]);
        $leaveRequestId = $this->fileLeave($this->buildFilingPayload(['start_date' => '2030-12-30', 'end_date' => '2031-01-02']))->assertCreated()->json('leave_request.id');
        $this->approveLeave($leaveRequestId)->assertOk();

        $cancelResponse = $this->cancelLeave($leaveRequestId)->assertOk();

        $this->assertSame(['approved', 'cancelled', ['2030' => '2.00', '2031' => '2.00']], [
            $cancelResponse->json('leave_request.events.1.to_status'),
            $cancelResponse->json('leave_request.status'),
            $cancelResponse->json('leave_request.events.2.payload.credited'),
        ]);
        $this->assertSame(['0.00', '0.00'], LeaveBalance::orderBy('year')->pluck('used')->all());
        $this->assertSame(2, LeaveBalanceEntry::where('entry_type', 'cancel_credit')->where('amount', '2.00')->where('leave_request_id', $leaveRequestId)->count());
        $this->assertSame(2, LeaveBalanceEntry::where('entry_type', 'request_debit')->where('amount', '-2.00')->count());
    }

    public function test_an_approved_request_cannot_be_cancelled_on_or_after_its_start_date(): void
    {
        $startingToday = $this->createRequestRow('approved', ['start_date' => '2030-09-20', 'end_date' => '2030-09-20']);
        $alreadyStarted = $this->createRequestRow('approved', ['start_date' => '2030-09-16', 'end_date' => '2030-09-23']);
        $startsTomorrow = $this->createRequestRow('approved', ['start_date' => '2030-09-21', 'end_date' => '2030-09-23']);

        $startedBody = ['message' => LeaveRequestDecisionController::STARTED_MESSAGE];
        $this->cancelLeave($startingToday->id)->assertUnprocessable()->assertExactJson($startedBody);
        $this->cancelLeave($alreadyStarted->id)->assertUnprocessable()->assertExactJson($startedBody);
        $this->cancelLeave($startsTomorrow->id)->assertOk()->assertJsonPath('leave_request.status', 'cancelled');
        $this->cancelLeave(self::MISSING_ID)->assertNotFound();
    }

    public function test_a_rejected_or_cancelled_request_is_not_cancellable(): void
    {
        $rejected = $this->createRequestRow('rejected', ['start_date' => '2030-10-07', 'end_date' => '2030-10-07']);
        $cancelled = $this->createRequestRow('cancelled', ['start_date' => '2030-10-08', 'end_date' => '2030-10-08']);
        $cancelledBody = ['message' => LeaveRequestDecisionController::NOT_CANCELLABLE_MESSAGE];

        $this->cancelLeave($rejected->id)->assertUnprocessable()->assertExactJson($cancelledBody);
        $this->cancelLeave($cancelled->id)->assertUnprocessable()->assertExactJson($cancelledBody);
        $this->assertSame(0, LeaveBalanceEntry::count());
    }

    public function test_on_dates_in_payroll_an_approved_request_stays_but_a_pending_one_can_be_cancelled(): void
    {
        $this->travelToManila('2030-08-25 12:00:00');
        $this->createPeriod(PayPeriod::STATUS_IN_PAYROLL);
        $approved = $this->createRequestRow('approved', ['start_date' => '2030-09-09', 'end_date' => '2030-09-09']);
        $pending = $this->createRequestRow('pending', ['start_date' => '2030-09-10', 'end_date' => '2030-09-10']);

        $this->cancelLeave($approved->id)->assertUnprocessable()->assertExactJson(['message' => Employee::TIMEKEEPING_LOCKED_MESSAGE]);
        $this->cancelLeave($pending->id)->assertOk()->assertJsonPath('leave_request.status', 'cancelled');
        $this->assertSame('approved', $approved->fresh()->status);
    }

    public function test_the_requester_and_another_hr_user_may_cancel(): void
    {
        $firstId = $this->fileLeave($this->buildFilingPayload(['leave_type_id' => $this->createLeaveType(['is_paid' => false])->id]))->assertCreated()->json('leave_request.id');
        $secondId = $this->fileLeave($this->buildFilingPayload(['start_date' => '2030-10-07', 'end_date' => '2030-10-07', 'leave_type_id' => $this->createLeaveType(['is_paid' => false])->id]))->assertCreated()->json('leave_request.id');
        $otherHr = User::factory()->hr()->create(['email' => 'second-hr@school.test']);

        $this->cancelLeave($firstId)->assertOk();
        $this->actAsUser($otherHr)->putJson(self::LEAVE_REQUESTS_URL.'/'.$secondId.'/cancel')->assertOk()->assertJsonPath('leave_request.cancelled_by.id', $otherHr->id);
        $this->actAsUser(User::factory()->teacher()->create(['email' => 'teacher@school.test']))->putJson(self::LEAVE_REQUESTS_URL.'/'.$secondId.'/cancel')->assertForbidden();
    }
}
