<?php

namespace Tests\Feature;

use App\Http\Controllers\TimeCorrectionController;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayPeriod;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Support\TimekeepingDecisionAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\TestCase;

class LeaveDecisionTest extends TestCase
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
        return ['employee_id' => $this->employee->id, 'leave_type_id' => $this->leaveType->id, 'start_date' => '2030-09-23', 'end_date' => '2030-09-24', 'reason' => 'Family matter', ...$overrides];
    }

    private function fileAsHr(array $overrides = []): int
    {
        return $this->fileLeave($this->buildFilingPayload($overrides))->assertCreated()->json('leave_request.id');
    }

    private function buildDecisionUrl(int $leaveRequestId, string $action = 'approve'): string
    {
        return self::LEAVE_REQUESTS_URL.'/'.$leaveRequestId.'/'.$action;
    }

    private function findBalance(): LeaveBalance
    {
        return LeaveBalance::where('employee_id', $this->employee->id)->where('year', 2030)->firstOrFail();
    }

    public function test_an_admin_approves_and_the_balance_is_debited(): void
    {
        $leaveRequestId = $this->fileAsHr();

        $approveResponse = $this->actAsAdmin()->putJson($this->buildDecisionUrl($leaveRequestId))->assertOk();

        $leaveRequest = $approveResponse->json('leave_request');
        $this->assertSame(self::LEAVE_REQUEST_DETAIL_KEYS, array_keys($leaveRequest));
        $this->assertSame(['approved', true], [$leaveRequest['status'], $leaveRequest['decided_by'] !== null]);
        $this->assertSame(['create', 'approve'], array_column($leaveRequest['events'], 'action'));
        $this->assertSame(['days' => '2.00', 'days_by_year' => ['2030' => '2.00']], $leaveRequest['events'][1]['payload']);
        $this->assertSame('2.00', $this->findBalance()->used);
        $this->assertDatabaseHas('leave_balance_entries', ['leave_balance_id' => $this->findBalance()->id, 'entry_type' => 'request_debit', 'amount' => '-2.00', 'leave_request_id' => $leaveRequestId]);
    }

    public function test_the_head_of_the_employees_department_approves(): void
    {
        $leaveRequestId = $this->fileAsHr();
        $headUser = $this->createHeadUser($this->employee);

        $this->actAsUser($headUser)->putJson($this->buildDecisionUrl($leaveRequestId))->assertOk()->assertJsonPath('leave_request.status', 'approved');
        $this->assertSame($headUser->id, LeaveRequest::find($leaveRequestId)->decided_by_user_id);
    }

    public function test_an_hr_user_who_is_not_the_head_is_not_permitted(): void
    {
        $leaveRequestId = $this->actAsAdmin()->postJson(self::LEAVE_REQUESTS_URL, $this->buildFilingPayload())->assertCreated()->json('leave_request.id');

        $this->actAsHr()->putJson($this->buildDecisionUrl($leaveRequestId))->assertForbidden()->assertExactJson(self::NOT_PERMITTED_BODY);
        $this->actAsHr()->putJson($this->buildDecisionUrl($leaveRequestId, 'reject'))->assertForbidden()->assertExactJson(self::NOT_PERMITTED_BODY);
        $this->assertSame('pending', LeaveRequest::find($leaveRequestId)->status);
    }

    public function test_the_requester_cannot_decide_their_own_request(): void
    {
        $leaveRequestId = $this->actAsAdmin()->postJson(self::LEAVE_REQUESTS_URL, $this->buildFilingPayload())->assertCreated()->json('leave_request.id');

        $this->actAsAdmin()->putJson($this->buildDecisionUrl($leaveRequestId))->assertForbidden()->assertExactJson(['message' => TimekeepingDecisionAccess::SELF_DECISION_MESSAGE]);
        $this->actAsAdmin()->putJson($this->buildDecisionUrl($leaveRequestId, 'reject'))->assertForbidden()->assertExactJson(['message' => TimekeepingDecisionAccess::SELF_DECISION_MESSAGE]);
    }

    public function test_a_head_cannot_decide_their_own_leave(): void
    {
        $headUser = $this->createHeadUser($this->employee);
        $headEmployee = Employee::where('user_id', $headUser->id)->first();
        $headEmployee->workScheduleAssignments()->create(['work_schedule_id' => WorkSchedule::findDefault()->id, 'effective_from' => '2020-01-01']);
        $leaveRequestId = $this->fileAsHr(['employee_id' => $headEmployee->id, 'leave_type_id' => $this->createLeaveType(['is_paid' => false])->id]);

        $this->actAsUser($headUser)->putJson($this->buildDecisionUrl($leaveRequestId))->assertForbidden()
            ->assertExactJson(['message' => TimekeepingDecisionAccess::SUBJECT_DECISION_MESSAGE]);
    }

    public function test_the_head_of_another_department_and_a_separated_head_are_refused(): void
    {
        $leaveRequestId = $this->fileAsHr();
        $otherEmployee = $this->createScheduledEmployee();
        $otherHead = $this->createHeadUser($otherEmployee);
        $this->actAsUser($otherHead)->putJson($this->buildDecisionUrl($leaveRequestId))->assertForbidden()->assertExactJson(self::NOT_PERMITTED_BODY);

        $ownHead = $this->createHeadUser($this->employee);
        Employee::where('user_id', $ownHead->id)->first()->forceFill(['employment_status' => Employee::STATUS_SEPARATED, 'separation_date' => '2030-08-31'])->save();
        $this->actAsUser($ownHead)->putJson($this->buildDecisionUrl($leaveRequestId))->assertForbidden()->assertExactJson(self::NOT_PERMITTED_BODY);
        $this->assertSame('pending', LeaveRequest::find($leaveRequestId)->status);
    }

    public function test_a_decided_request_cannot_be_decided_again(): void
    {
        $rejectedId = $this->fileAsHr();
        $approvedId = $this->fileAsHr(['start_date' => '2030-10-07', 'end_date' => '2030-10-07']);

        $rejectResponse = $this->actAsAdmin()->putJson($this->buildDecisionUrl($rejectedId, 'reject'))->assertOk();
        $this->assertSame(['rejected', 'reject', 'pending', 'rejected', []], [
            $rejectResponse->json('leave_request.status'), $rejectResponse->json('leave_request.events.1.action'), $rejectResponse->json('leave_request.events.1.from_status'),
            $rejectResponse->json('leave_request.events.1.to_status'), $rejectResponse->json('leave_request.events.1.payload'),
        ]);
        $this->approveLeave($approvedId)->assertOk();

        $notPendingBody = ['message' => TimeCorrectionController::NOT_PENDING_MESSAGE];
        $this->approveLeave($rejectedId)->assertUnprocessable()->assertExactJson($notPendingBody);
        $this->approveLeave($approvedId)->assertUnprocessable()->assertExactJson($notPendingBody);
        $this->actAsAdmin()->putJson($this->buildDecisionUrl($approvedId, 'reject'))->assertUnprocessable()->assertExactJson($notPendingBody);
        $this->assertSame(1, LeaveBalanceEntry::where('entry_type', 'request_debit')->count());
    }

    public function test_approval_on_a_locked_date_is_refused_but_rejection_is_allowed(): void
    {
        $this->createPeriod(PayPeriod::STATUS_IN_PAYROLL);
        $unpaidType = $this->createLeaveType(['is_paid' => false]);
        $baseFields = ['employee_id' => $this->employee->id, 'leave_type_id' => $unpaidType->id, 'start_date' => '2030-09-09', 'end_date' => '2030-09-09', 'requested_by_user_id' => User::factory()->hr()->create()->id];
        $approveId = LeaveRequest::factory()->create($baseFields)->id;
        $rejectId = LeaveRequest::factory()->create([...$baseFields, 'start_date' => '2030-09-10', 'end_date' => '2030-09-10'])->id;

        $this->approveLeave($approveId)->assertUnprocessable()->assertExactJson(['message' => Employee::TIMEKEEPING_LOCKED_MESSAGE]);
        $this->actAsAdmin()->putJson($this->buildDecisionUrl($rejectId, 'reject'))->assertOk()->assertJsonPath('leave_request.status', 'rejected');
        $this->assertSame('pending', LeaveRequest::find($approveId)->status);
    }

    public function test_approval_counts_the_days_again_after_a_holiday_is_declared(): void
    {
        $leaveRequestId = $this->fileAsHr(['start_date' => '2030-09-23', 'end_date' => '2030-09-25']);
        $this->assertSame('3.00', LeaveRequest::find($leaveRequestId)->days);
        Holiday::factory()->create(['date' => '2030-09-24', 'type' => Holiday::TYPE_REGULAR]);

        $this->approveLeave($leaveRequestId)->assertOk()->assertJsonPath('leave_request.days', '2.00')->assertJsonPath('leave_request.days_by_year', ['2030' => '2.00']);

        $this->assertSame('2.00', $this->findBalance()->used);
        $this->assertDatabaseHas('leave_balance_entries', ['entry_type' => 'request_debit', 'amount' => '-2.00']);
    }

    public function test_a_teacher_who_heads_the_department_gets_the_role_gate_403(): void
    {
        $leaveRequestId = $this->fileAsHr();
        $teacherUser = User::factory()->teacher()->create(['email' => 'teacher-head@school.test']);
        $headEmployee = Employee::factory()->linkedTo($teacherUser)->create();
        $department = Department::factory()->create(['head_employee_id' => $headEmployee->id]);
        $this->employee->forceFill(['department_id' => $department->id])->save();

        $this->actAsUser($teacherUser)->putJson($this->buildDecisionUrl($leaveRequestId))->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
        $this->actAsUser($teacherUser)->putJson($this->buildDecisionUrl($leaveRequestId, 'cancel'))->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }
}
