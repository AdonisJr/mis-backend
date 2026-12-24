<?php

namespace Tests\Feature;

use App\Http\Requests\ListDepartmentApprovalsRequest;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OvertimeRequest;
use App\Models\TimeCorrection;
use App\Models\User;
use App\Support\TimekeepingDecisionAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\Feature\Concerns\InteractsWithSelfService;
use Tests\TestCase;

class DepartmentApprovalTest extends TestCase
{
    use InteractsWithLeave;
    use InteractsWithSelfService;
    use RefreshDatabase;

    private const APPROVALS_URL = self::ME_URL.'/approvals';

    private Employee $subject;

    private User $headUser;

    private LeaveType $leaveType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->subject = $this->createScheduledEmployee();
        $this->headUser = $this->createEmployeeHeadUser($this->subject);
        $this->leaveType = $this->createLeaveType(['is_paid' => false]);
    }

    private function createSubjectLeave(array $overrides = []): LeaveRequest
    {
        return LeaveRequest::factory()->create(['employee_id' => $this->subject->id, 'leave_type_id' => $this->leaveType->id, 'start_date' => '2030-09-23', 'end_date' => '2030-09-23', 'days_by_year' => [2030 => '1.00'], ...$overrides]);
    }

    public function test_the_three_lists_hold_only_the_heads_department_oldest_first(): void
    {
        $firstLeave = $this->createSubjectLeave();
        $secondLeave = $this->createSubjectLeave(['start_date' => '2030-09-24', 'end_date' => '2030-09-24']);
        $correction = TimeCorrection::factory()->create(['employee_id' => $this->subject->id]);
        $overtime = OvertimeRequest::factory()->create(['employee_id' => $this->subject->id]);
        $this->createSubjectLeave(['status' => LeaveRequest::STATUS_APPROVED]);
        LeaveRequest::factory()->create();
        TimeCorrection::factory()->create();
        OvertimeRequest::factory()->create();

        $leaveResponse = $this->actAsUser($this->headUser)->getJson(self::APPROVALS_URL.'/leave-requests')->assertOk();
        $correctionResponse = $this->actAsUser($this->headUser)->getJson(self::APPROVALS_URL.'/time-corrections')->assertOk();
        $overtimeResponse = $this->actAsUser($this->headUser)->getJson(self::APPROVALS_URL.'/overtime-requests')->assertOk();

        $this->assertSame([$firstLeave->id, $secondLeave->id], $leaveResponse->json('leave_requests.*.id'));
        $this->assertSame([$correction->id], $correctionResponse->json('time_corrections.*.id'));
        $this->assertSame([$overtime->id], $overtimeResponse->json('overtime_requests.*.id'));
        $this->assertTrue($leaveResponse->json('leave_requests.0.can_decide'));
        $this->assertSame(self::PAGE_META_KEYS, array_keys($leaveResponse->json('meta')));
    }

    public function test_the_heads_own_rows_and_rows_the_head_entered_are_excluded(): void
    {
        $headEmployee = $this->headUser->employee;
        $headEmployee->forceFill(['department_id' => $this->subject->department_id])->save();
        LeaveRequest::factory()->create(['employee_id' => $headEmployee->id, 'leave_type_id' => $this->leaveType->id]);
        $this->createSubjectLeave(['requested_by_user_id' => $this->headUser->id]);
        $visibleLeave = $this->createSubjectLeave();

        $this->actAsUser($this->headUser)->getJson(self::APPROVALS_URL.'/leave-requests')->assertOk()->assertJsonPath('leave_requests.*.id', [$visibleLeave->id]);
    }

    public function test_a_non_head_gets_403_on_the_lists(): void
    {
        $plainUser = $this->createSelfServiceUser();

        foreach (['leave-requests', 'time-corrections', 'overtime-requests'] as $listPath) {
            $this->actAsUser($plainUser)->getJson(self::APPROVALS_URL.'/'.$listPath)->assertForbidden()->assertExactJson(['message' => ListDepartmentApprovalsRequest::NOT_HEAD_MESSAGE]);
        }
    }

    public function test_head_approves_a_leave_and_the_subject_is_notified(): void
    {
        $subjectUser = User::factory()->employee()->create();
        $this->subject->forceFill(['user_id' => $subjectUser->id])->save();
        $leaveRequest = $this->createSubjectLeave();

        $this->actAsUser($this->headUser)->putJson(self::APPROVALS_URL.'/leave-requests/'.$leaveRequest->id.'/approve')
            ->assertOk()
            ->assertJsonPath('leave_request.status', 'approved')
            ->assertJsonPath('leave_request.decided_by.id', $this->headUser->id);

        $notification = $subjectUser->notifications()->firstOrFail();
        $this->assertSame(['leave_request', $leaveRequest->id, 'approved', 'Your leave request of 2030-09-23 was approved.'], [$notification->data['kind'], $notification->data['subject_id'], $notification->data['status'], $notification->data['body']]);
    }

    public function test_head_rejects_a_correction_and_an_overtime_request(): void
    {
        $correction = TimeCorrection::factory()->create(['employee_id' => $this->subject->id, 'date' => '2030-09-03']);
        $overtime = OvertimeRequest::factory()->create(['employee_id' => $this->subject->id, 'date' => '2030-09-03']);

        $this->actAsUser($this->headUser)->putJson(self::APPROVALS_URL.'/time-corrections/'.$correction->id.'/reject')->assertOk()->assertJsonPath('time_correction.status', 'rejected');
        $this->actAsUser($this->headUser)->putJson(self::APPROVALS_URL.'/overtime-requests/'.$overtime->id.'/reject')->assertOk()->assertJsonPath('overtime_request.status', 'rejected');
    }

    public function test_a_request_of_another_department_is_403(): void
    {
        $otherEmployee = $this->createScheduledEmployee(['department_id' => Department::factory()->create()->id]);
        $otherLeave = LeaveRequest::factory()->create(['employee_id' => $otherEmployee->id, 'leave_type_id' => $this->leaveType->id, 'start_date' => '2030-09-23', 'end_date' => '2030-09-23']);

        $this->actAsUser($this->headUser)->putJson(self::APPROVALS_URL.'/leave-requests/'.$otherLeave->id.'/approve')
            ->assertForbidden()
            ->assertExactJson(['message' => TimekeepingDecisionAccess::NOT_PERMITTED_MESSAGE]);
        $this->assertSame('pending', $otherLeave->refresh()->status);
    }

    public function test_the_heads_own_request_and_a_request_they_entered_are_403(): void
    {
        $ownLeave = LeaveRequest::factory()->create(['employee_id' => $this->headUser->employee->id, 'leave_type_id' => $this->leaveType->id, 'requested_by_user_id' => $this->headUser->id]);
        $subjectLeave = $this->createSubjectLeave(['requested_by_user_id' => $this->headUser->id]);

        $this->actAsUser($this->headUser)->putJson(self::APPROVALS_URL.'/leave-requests/'.$ownLeave->id.'/approve')->assertForbidden()->assertExactJson(['message' => TimekeepingDecisionAccess::SELF_DECISION_MESSAGE]);
        $this->actAsUser($this->headUser)->putJson(self::APPROVALS_URL.'/leave-requests/'.$subjectLeave->id.'/reject')->assertForbidden()->assertExactJson(['message' => TimekeepingDecisionAccess::SELF_DECISION_MESSAGE]);
        $subjectCorrection = TimeCorrection::factory()->create(['employee_id' => $this->headUser->employee->id]);
        $this->actAsUser($this->headUser)->putJson(self::APPROVALS_URL.'/time-corrections/'.$subjectCorrection->id.'/approve')->assertForbidden()->assertExactJson(['message' => TimekeepingDecisionAccess::SUBJECT_DECISION_MESSAGE]);
    }

    public function test_separated_head_gets_403(): void
    {
        $this->headUser->employee->forceFill(['employment_status' => Employee::STATUS_SEPARATED])->save();
        $leaveRequest = $this->createSubjectLeave();

        $this->actAsUser($this->headUser)->getJson(self::APPROVALS_URL.'/leave-requests')->assertForbidden()->assertExactJson(['message' => ListDepartmentApprovalsRequest::NOT_HEAD_MESSAGE]);
        $this->actAsUser($this->headUser)->putJson(self::APPROVALS_URL.'/leave-requests/'.$leaveRequest->id.'/approve')->assertForbidden()->assertExactJson(['message' => TimekeepingDecisionAccess::NOT_PERMITTED_MESSAGE]);
    }
}
