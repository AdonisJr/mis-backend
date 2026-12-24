<?php

namespace Tests\Feature;

use App\Http\Controllers\LeaveRequestDecisionController;
use App\Http\Requests\StoreLeaveRequestRequest;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\Feature\Concerns\InteractsWithSelfService;
use Tests\TestCase;

class SelfLeaveTest extends TestCase
{
    use InteractsWithLeave;
    use InteractsWithSelfService;
    use RefreshDatabase;

    private const LEAVE_OPTION_KEYS = ['id', 'code', 'name', 'is_paid', 'is_half_day_allowed', 'requires_confirmation', 'max_days_per_request'];

    private User $employeeUser;

    private LeaveType $leaveType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employeeUser = $this->createSelfServiceUser();
        $this->leaveType = $this->createLeaveType(['is_paid' => false]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildOwnPayload(array $overrides = []): array
    {
        return ['leave_type_id' => $this->leaveType->id, 'start_date' => '2030-09-23', 'end_date' => '2030-09-25', 'reason' => 'Family matter', ...$overrides];
    }

    private function fileOwnLeave(): int
    {
        return $this->actAsUser($this->employeeUser)->postJson(self::ME_URL.'/leave-requests', $this->buildOwnPayload())->assertCreated()->json('leave_request.id');
    }

    public function test_leave_types_hide_inactive_and_confirmation_types(): void
    {
        $confirmationType = $this->createLeaveType(['requires_confirmation' => true]);
        $inactiveType = $this->createLeaveType(['is_active' => false]);

        $typesResponse = $this->actAsUser($this->employeeUser)->getJson(self::ME_URL.'/leave-types')->assertOk();

        $listedIds = $typesResponse->json('leave_types.*.id');
        $this->assertContains($this->leaveType->id, $listedIds);
        $this->assertNotContains($confirmationType->id, $listedIds);
        $this->assertNotContains($inactiveType->id, $listedIds);
        $this->assertSame(self::LEAVE_OPTION_KEYS, array_keys($typesResponse->json('leave_types.0')));
        $this->assertSame(array_unique(array_column($typesResponse->json('leave_types'), 'requires_confirmation')), [false]);
    }

    public function test_balances_are_the_callers_own(): void
    {
        $this->prepareBalance($this->employeeUser->employee, $this->leaveType)->create(['year' => 2030]);

        $balanceResponse = $this->actAsUser($this->employeeUser)->getJson(self::ME_URL.'/leave-balances?year=2030')->assertOk();

        $this->assertSame(['employee', 'year', 'balances'], array_keys($balanceResponse->json()));
        $this->assertSame($this->employeeUser->employee->id, $balanceResponse->json('employee.id'));
        $this->assertSame(self::BALANCE_KEYS, array_keys($balanceResponse->json('balances.0')));
        $this->actAsUser($this->employeeUser)->getJson(self::ME_URL.'/leave-balances?year=1999')->assertUnprocessable()->assertJsonValidationErrors('year');
    }

    public function test_day_count_previews_the_callers_working_dates(): void
    {
        $this->actAsUser($this->employeeUser)->getJson(self::ME_URL.'/leave-requests/day-count?start_date=2030-09-23&end_date=2030-09-25')
            ->assertOk()
            ->assertJsonPath('days', '3.00')
            ->assertJsonPath('working_dates', ['2030-09-23', '2030-09-24', '2030-09-25']);
        $this->actAsUser($this->employeeUser)->getJson(self::ME_URL.'/leave-requests/day-count?start_date=2030-09-25&end_date=2030-09-23')->assertUnprocessable();
    }

    public function test_files_leave_for_self_ignoring_a_posted_employee_id(): void
    {
        $otherEmployee = $this->createScheduledEmployee();

        $createResponse = $this->actAsUser($this->employeeUser)->postJson(self::ME_URL.'/leave-requests', $this->buildOwnPayload(['employee_id' => $otherEmployee->id]))->assertCreated();

        $leaveRequest = $createResponse->json('leave_request');
        $this->assertSame(self::LEAVE_REQUEST_DETAIL_KEYS, array_keys($leaveRequest));
        $this->assertSame([$this->employeeUser->employee->id, true, false, $this->employeeUser->id], [$leaveRequest['employee']['id'], $leaveRequest['can_cancel'], $leaveRequest['is_confirmed'], $leaveRequest['requested_by']['id']]);
        $this->assertSame(0, LeaveRequest::where('employee_id', $otherEmployee->id)->count());
    }

    public function test_hr_filing_rules_are_reused(): void
    {
        $this->fileOwnLeave();

        $this->actAsUser($this->employeeUser)->postJson(self::ME_URL.'/leave-requests', $this->buildOwnPayload())
            ->assertUnprocessable()
            ->assertJsonPath('errors.start_date.0', StoreLeaveRequestRequest::OVERLAP_MESSAGE);
        $this->actAsUser($this->employeeUser)->postJson(self::ME_URL.'/leave-requests', $this->buildOwnPayload(['reason' => '', 'start_date' => '2030-10-07', 'end_date' => '2030-10-08']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
        $this->assertSame(1, LeaveRequest::count());
    }

    public function test_requires_confirmation_type_is_422_on_me(): void
    {
        $confirmationType = $this->createLeaveType(['requires_confirmation' => true]);

        $this->actAsUser($this->employeeUser)->postJson(self::ME_URL.'/leave-requests', $this->buildOwnPayload(['leave_type_id' => $confirmationType->id, 'is_confirmed' => true]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.is_confirmed.0', StoreLeaveRequestRequest::CONFIRMATION_MESSAGE);
        $this->assertSame(0, LeaveRequest::count());
    }

    public function test_own_list_has_a_pending_only_can_cancel(): void
    {
        $pendingId = $this->fileOwnLeave();
        $approvedRequest = LeaveRequest::factory()->approved()->create(['employee_id' => $this->employeeUser->employee->id, 'leave_type_id' => $this->leaveType->id, 'start_date' => '2030-10-14', 'end_date' => '2030-10-14']);
        LeaveRequest::factory()->create();

        $listResponse = $this->actAsUser($this->employeeUser)->getJson(self::ME_URL.'/leave-requests')->assertOk();

        $canCancelById = array_column($listResponse->json('leave_requests'), 'can_cancel', 'id');
        $this->assertSame([$approvedRequest->id => false, $pendingId => true], $canCancelById);
        $this->assertSame(self::LEAVE_REQUEST_KEYS, array_keys($listResponse->json('leave_requests.0')));
        $this->assertSame(self::PAGE_META_KEYS, array_keys($listResponse->json('meta')));
    }

    public function test_cancelling_a_pending_request(): void
    {
        $pendingId = $this->fileOwnLeave();

        $cancelResponse = $this->actAsUser($this->employeeUser)->putJson(self::ME_URL.'/leave-requests/'.$pendingId.'/cancel')->assertOk();

        $this->assertSame(['cancelled', false, $this->employeeUser->id], [$cancelResponse->json('leave_request.status'), $cancelResponse->json('leave_request.can_cancel'), $cancelResponse->json('leave_request.cancelled_by.id')]);
        $this->assertSame(0, $this->employeeUser->notifications()->count());
    }

    public function test_cancelling_an_approved_request_is_422(): void
    {
        $approvedRequest = LeaveRequest::factory()->approved()->create(['employee_id' => $this->employeeUser->employee->id, 'leave_type_id' => $this->leaveType->id]);

        $this->actAsUser($this->employeeUser)->putJson(self::ME_URL.'/leave-requests/'.$approvedRequest->id.'/cancel')
            ->assertUnprocessable()
            ->assertExactJson(['message' => LeaveRequestDecisionController::OWN_CANCEL_MESSAGE]);
        $this->assertSame('approved', $approvedRequest->refresh()->status);
    }

    public function test_another_employees_request_is_404_on_cancel(): void
    {
        $otherRequest = LeaveRequest::factory()->create();

        $this->actAsUser($this->employeeUser)->putJson(self::ME_URL.'/leave-requests/'.$otherRequest->id.'/cancel')->assertNotFound();
        $this->assertSame('pending', $otherRequest->refresh()->status);
    }
}
