<?php

namespace Tests\Feature;

use App\Http\Requests\StoreLeaveRequestRequest;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\TestCase;

class LeaveRequestFilingTest extends TestCase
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
        $this->leaveType = $this->createLeaveType(['is_paid' => false]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildFilingPayload(array $overrides = []): array
    {
        return ['employee_id' => $this->employee->id, 'leave_type_id' => $this->leaveType->id, 'start_date' => '2030-09-23', 'end_date' => '2030-09-25', 'reason' => 'Family matter', ...$overrides];
    }

    public function test_create_returns_201_with_the_detail_keys_the_days_and_a_create_event(): void
    {
        $createResponse = $this->fileLeave($this->buildFilingPayload())->assertCreated();

        $leaveRequest = $createResponse->json('leave_request');
        $this->assertSame(['leave_request'], array_keys($createResponse->json()));
        $this->assertSame(self::LEAVE_REQUEST_DETAIL_KEYS, array_keys($leaveRequest));
        $this->assertSame(self::EMPLOYEE_REF_KEYS, array_keys($leaveRequest['employee']));
        $this->assertSame(self::LEAVE_TYPE_REF_KEYS, array_keys($leaveRequest['leave_type']));
        $this->assertSame(['pending', '3.00', ['2030' => '3.00'], false, true, null, null], [
            $leaveRequest['status'], $leaveRequest['days'], $leaveRequest['days_by_year'], $leaveRequest['is_confirmed'], $leaveRequest['can_cancel'], $leaveRequest['decided_by'], $leaveRequest['cancelled_by'],
        ]);
        $this->assertSame(self::EVENT_KEYS, array_keys($leaveRequest['events'][0]));
        $this->assertSame(['create', null, 'pending', ['days' => '3.00', 'days_by_year' => ['2030' => '3.00']]], [
            $leaveRequest['events'][0]['action'], $leaveRequest['events'][0]['from_status'], $leaveRequest['events'][0]['to_status'], $leaveRequest['events'][0]['payload'],
        ]);
        $this->assertDatabaseHas('leave_requests', ['id' => $leaveRequest['id'], 'is_paid' => false, 'requested_by_user_id' => $leaveRequest['requested_by']['id']]);
    }

    public function test_create_rejects_invalid_fields_on_the_exact_key(): void
    {
        $invalidPayloads = [
            ['reason', ['reason' => '']],
            ['reason', ['reason' => str_repeat('A', 501)]],
            ['start_date', ['start_date' => null]],
            ['start_date', ['start_date' => '23/09/2030']],
            ['start_date', ['start_date' => '1999-12-31', 'end_date' => '2000-01-03']],
            ['end_date', ['end_date' => '2030-09-20']],
            ['end_date', ['end_date' => '2031-09-25']],
            ['end_date', ['end_date' => '2101-01-01']],
            ['leave_type_id', ['leave_type_id' => null]],
            ['leave_type_id', ['leave_type_id' => self::MISSING_ID]],
            ['employee_id', ['employee_id' => self::MISSING_ID]],
            ['is_confirmed', ['is_confirmed' => 'maybe']],
            ['half_day_portion', ['half_day_portion' => 'noon']],
        ];

        foreach ($invalidPayloads as [$errorKey, $overrides]) {
            $this->fileLeave($this->buildFilingPayload($overrides))->assertUnprocessable()->assertJsonValidationErrors([$errorKey]);
        }

        $this->fileLeave($this->buildFilingPayload(['start_date' => '2030-01-01', 'end_date' => '2031-01-02']))->assertUnprocessable()
            ->assertJsonValidationErrors(['end_date' => StoreLeaveRequestRequest::SPAN_MESSAGE]);
    }

    public function test_pending_and_approved_ranges_overlap_but_rejected_and_cancelled_ones_do_not(): void
    {
        $pendingId = $this->fileLeave($this->buildFilingPayload())->assertCreated()->json('leave_request.id');
        $overlapPayload = $this->buildFilingPayload(['start_date' => '2030-09-25', 'end_date' => '2030-09-27']);

        $this->fileLeave($overlapPayload)->assertUnprocessable()->assertJsonValidationErrors(['start_date' => StoreLeaveRequestRequest::OVERLAP_MESSAGE]);
        $this->approveLeave($pendingId)->assertOk();
        $this->fileLeave($this->buildFilingPayload(['start_date' => '2030-09-23', 'end_date' => '2030-09-23']))->assertUnprocessable()
            ->assertJsonValidationErrors(['start_date' => StoreLeaveRequestRequest::OVERLAP_MESSAGE]);

        LeaveRequest::factory()->rejected()->create(['employee_id' => $this->employee->id, 'leave_type_id' => $this->leaveType->id, 'start_date' => '2030-09-30', 'end_date' => '2030-10-02']);
        LeaveRequest::factory()->cancelled()->create(['employee_id' => $this->employee->id, 'leave_type_id' => $this->leaveType->id, 'start_date' => '2030-10-07', 'end_date' => '2030-10-09']);

        $this->fileLeave($this->buildFilingPayload(['start_date' => '2030-09-30', 'end_date' => '2030-10-02']))->assertCreated();
        $this->fileLeave($this->buildFilingPayload(['start_date' => '2030-10-07', 'end_date' => '2030-10-09']))->assertCreated();
    }

    public function test_dates_that_cover_no_working_day_are_refused(): void
    {
        $this->fileLeave($this->buildFilingPayload(['start_date' => '2030-09-21', 'end_date' => '2030-09-22']))->assertUnprocessable()
            ->assertJsonValidationErrors(['start_date' => StoreLeaveRequestRequest::ZERO_DAYS_MESSAGE]);
    }

    public function test_a_date_in_a_pay_period_in_payroll_is_refused_with_a_message(): void
    {
        $this->createPeriod(PayPeriod::STATUS_IN_PAYROLL);

        $this->fileLeave($this->buildFilingPayload(['start_date' => '2030-09-09', 'end_date' => '2030-09-09']))->assertUnprocessable()
            ->assertExactJson(['message' => Employee::TIMEKEEPING_LOCKED_MESSAGE]);
        $this->assertSame(0, LeaveRequest::count());
    }

    public function test_the_list_returns_the_keys_in_order_with_filters_and_meta(): void
    {
        $otherEmployee = $this->createScheduledEmployee();
        $otherType = $this->createLeaveType(['is_paid' => false]);
        $firstId = $this->fileLeave($this->buildFilingPayload(['start_date' => '2030-09-23', 'end_date' => '2030-09-23']))->assertCreated()->json('leave_request.id');
        $secondId = $this->fileLeave($this->buildFilingPayload(['start_date' => '2030-10-07', 'end_date' => '2030-10-07', 'leave_type_id' => $otherType->id]))->assertCreated()->json('leave_request.id');
        $thirdId = $this->fileLeave($this->buildFilingPayload(['employee_id' => $otherEmployee->id, 'start_date' => '2030-09-30', 'end_date' => '2030-09-30']))->assertCreated()->json('leave_request.id');
        $this->approveLeave($thirdId)->assertOk();

        $listResponse = $this->actAsHr()->getJson(self::LEAVE_REQUESTS_URL)->assertOk();

        $this->assertSame(['leave_requests', 'meta'], array_keys($listResponse->json()));
        $this->assertSame(self::LEAVE_REQUEST_KEYS, array_keys($listResponse->json('leave_requests.0')));
        $this->assertSame([$secondId, $thirdId, $firstId], array_column($listResponse->json('leave_requests'), 'id'));
        $this->assertSame(self::PAGE_META_KEYS, array_keys($listResponse->json('meta')));
        $this->assertSame(3, $listResponse->json('meta.total'));
        $this->assertSame([true, false], [$listResponse->json('leave_requests.0.can_cancel'), $listResponse->json('leave_requests.1.can_decide')]);
        $this->assertSame([$thirdId], array_column($this->actAsHr()->getJson(self::LEAVE_REQUESTS_URL.'?status=approved')->json('leave_requests'), 'id'));
        $this->assertSame([$thirdId], array_column($this->actAsHr()->getJson(self::LEAVE_REQUESTS_URL.'?employee_id='.$otherEmployee->id)->json('leave_requests'), 'id'));
        $this->assertSame([$secondId], array_column($this->actAsHr()->getJson(self::LEAVE_REQUESTS_URL.'?leave_type_id='.$otherType->id)->json('leave_requests'), 'id'));
        $this->assertSame([$thirdId], array_column($this->actAsHr()->getJson(self::LEAVE_REQUESTS_URL.'?date_from=2030-09-27&date_to=2030-10-02')->json('leave_requests'), 'id'));
        $this->actAsHr()->getJson(self::LEAVE_REQUESTS_URL.'?status=gone')->assertUnprocessable()->assertJsonValidationErrors(['status']);
        $this->actAsHr()->getJson(self::LEAVE_REQUESTS_URL.'?date_from=2030-09-27&date_to=2030-09-01')->assertUnprocessable()->assertJsonValidationErrors(['date_to']);
    }

    public function test_show_returns_the_detail_with_events_and_an_unknown_id_is_404(): void
    {
        $leaveRequestId = $this->fileLeave($this->buildFilingPayload())->assertCreated()->json('leave_request.id');
        $this->approveLeave($leaveRequestId)->assertOk();

        $showResponse = $this->actAsHr()->getJson(self::LEAVE_REQUESTS_URL.'/'.$leaveRequestId)->assertOk();

        $this->assertSame(self::LEAVE_REQUEST_DETAIL_KEYS, array_keys($showResponse->json('leave_request')));
        $this->assertSame(['create', 'approve'], array_column($showResponse->json('leave_request.events'), 'action'));
        $this->assertSame(['pending', 'approved'], [$showResponse->json('leave_request.events.1.from_status'), $showResponse->json('leave_request.events.1.to_status')]);
        $this->actAsHr()->getJson(self::LEAVE_REQUESTS_URL.'/'.self::MISSING_ID)->assertNotFound();
    }
}
