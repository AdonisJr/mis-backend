<?php

namespace Tests\Feature;

use App\Http\Controllers\TimeCorrectionController;
use App\Models\Department;
use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Models\OvertimeRequestEvent;
use App\Models\User;
use App\Support\TimekeepingDecisionAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithTimekeeping;
use Tests\TestCase;

class OvertimeRequestTest extends TestCase
{
    use InteractsWithTimekeeping;
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employee = $this->createScheduledEmployee();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildOvertimePayload(array $overrides = []): array
    {
        return ['employee_id' => $this->employee->id, 'date' => '2030-09-03', 'hours' => '1.5', 'reason' => 'Year-end inventory', ...$overrides];
    }

    private function createOvertimeAsAdmin(array $overrides = []): int
    {
        return $this->actAsAdmin()->postJson(self::OVERTIME_REQUESTS_URL, $this->buildOvertimePayload($overrides))->assertCreated()->json('overtime_request.id');
    }

    private function buildDecisionUrl(int $overtimeId, string $action = 'approve'): string
    {
        return self::OVERTIME_REQUESTS_URL.'/'.$overtimeId.'/'.$action;
    }

    public function test_create_returns_201_with_the_detail_keys_and_a_create_event(): void
    {
        $createResponse = $this->actAsHr()->postJson(self::OVERTIME_REQUESTS_URL, $this->buildOvertimePayload())->assertCreated();

        $overtime = $createResponse->json('overtime_request');
        $this->assertSame(['overtime_request'], array_keys($createResponse->json()));
        $this->assertSame(self::OVERTIME_DETAIL_KEYS, array_keys($overtime));
        $this->assertSame(['pending', '1.50', '2030-09-03'], [$overtime['status'], $overtime['hours'], $overtime['date']]);
        $this->assertSame(self::EVENT_KEYS, array_keys($overtime['events'][0]));
        $this->assertSame(['create', null, 'pending', ['hours' => '1.50']], [$overtime['events'][0]['action'], $overtime['events'][0]['from_status'], $overtime['events'][0]['to_status'], $overtime['events'][0]['payload']]);
    }

    public function test_create_rejects_invalid_fields_on_the_exact_key(): void
    {
        $invalidPayloads = [
            ['hours', ['hours' => null]],
            ['hours', ['hours' => '0']],
            ['hours', ['hours' => '-1']],
            ['hours', ['hours' => '24.01']],
            ['hours', ['hours' => '1.005']],
            ['hours', ['hours' => 'abc']],
            ['reason', ['reason' => str_repeat('A', 501)]],
            ['reason', ['reason' => '']],
            ['date', ['date' => '03/09/2030']],
            ['employee_id', ['employee_id' => self::MISSING_ID]],
        ];

        foreach ($invalidPayloads as [$errorKey, $overrides]) {
            $this->actAsHr()->postJson(self::OVERTIME_REQUESTS_URL, $this->buildOvertimePayload($overrides))->assertUnprocessable()->assertJsonValidationErrors([$errorKey]);
        }

        $this->actAsHr()->postJson(self::OVERTIME_REQUESTS_URL, $this->buildOvertimePayload(['hours' => '24']))->assertCreated();
        $this->assertSame(1, OvertimeRequest::count());
    }

    public function test_an_advance_request_for_a_future_date_is_allowed(): void
    {
        $this->actAsHr()->postJson(self::OVERTIME_REQUESTS_URL, $this->buildOvertimePayload(['date' => '2030-10-30']))->assertCreated()->assertJsonPath('overtime_request.date', '2030-10-30');
    }

    public function test_list_returns_the_keys_with_filters_order_and_meta(): void
    {
        $otherEmployee = $this->createScheduledEmployee();
        $this->createOvertimeAsAdmin(['date' => '2030-09-02']);
        $this->createOvertimeAsAdmin(['date' => '2030-09-04']);
        $this->createOvertimeAsAdmin(['date' => '2030-09-03', 'employee_id' => $otherEmployee->id]);

        $listResponse = $this->actAsHr()->getJson(self::OVERTIME_REQUESTS_URL)->assertOk();

        $this->assertSame(['overtime_requests', 'meta'], array_keys($listResponse->json()));
        $this->assertSame(self::OVERTIME_KEYS, array_keys($listResponse->json('overtime_requests.0')));
        $this->assertSame(['2030-09-04', '2030-09-03', '2030-09-02'], array_column($listResponse->json('overtime_requests'), 'date'));
        $this->assertSame(self::PAGE_META_KEYS, array_keys($listResponse->json('meta')));
        $this->actAsHr()->getJson(self::OVERTIME_REQUESTS_URL.'?employee_id='.$otherEmployee->id)->assertOk()->assertJsonCount(1, 'overtime_requests');
        $this->actAsHr()->getJson(self::OVERTIME_REQUESTS_URL.'?date_from=2030-09-03&date_to=2030-09-04')->assertOk()->assertJsonCount(2, 'overtime_requests');
        $this->actAsHr()->getJson(self::OVERTIME_REQUESTS_URL.'?status=rejected')->assertOk()->assertJsonCount(0, 'overtime_requests');
        $this->actAsHr()->getJson(self::OVERTIME_REQUESTS_URL.'?status=bogus')->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_show_returns_the_detail_with_events_and_404_for_an_unknown_id(): void
    {
        $overtimeId = $this->createOvertimeAsAdmin();

        $this->actAsHr()->getJson(self::OVERTIME_REQUESTS_URL.'/'.$overtimeId)->assertOk()->assertJsonCount(1, 'overtime_request.events');
        $this->actAsHr()->getJson(self::OVERTIME_REQUESTS_URL.'/'.self::MISSING_ID)->assertNotFound();
    }

    public function test_an_admin_and_the_department_head_approve_with_an_approve_event(): void
    {
        $headUser = $this->createHeadUser($this->employee);
        $firstId = $this->actAsHr()->postJson(self::OVERTIME_REQUESTS_URL, $this->buildOvertimePayload())->assertCreated()->json('overtime_request.id');
        $secondId = $this->actAsHr()->postJson(self::OVERTIME_REQUESTS_URL, $this->buildOvertimePayload(['date' => '2030-09-04']))->assertCreated()->json('overtime_request.id');

        $adminResponse = $this->actAsAdmin()->putJson($this->buildDecisionUrl($firstId))->assertOk();
        $this->actAsUser($headUser)->putJson($this->buildDecisionUrl($secondId))->assertOk()->assertJsonPath('overtime_request.decided_by.id', $headUser->id);

        $this->assertSame(['approved', 'approve', ['hours' => '1.50']], [
            $adminResponse->json('overtime_request.status'), $adminResponse->json('overtime_request.events.1.action'), $adminResponse->json('overtime_request.events.1.payload'),
        ]);
    }

    public function test_an_hr_user_who_is_not_the_head_and_the_requester_are_refused(): void
    {
        $adminUser = User::factory()->admin()->create();
        $ownId = $this->actAsUser($adminUser)->postJson(self::OVERTIME_REQUESTS_URL, $this->buildOvertimePayload())->assertCreated()->json('overtime_request.id');
        $otherId = $this->createOvertimeAsAdmin(['date' => '2030-09-04']);

        $this->actAsUser($adminUser)->putJson($this->buildDecisionUrl($ownId))->assertForbidden()->assertExactJson(['message' => TimekeepingDecisionAccess::SELF_DECISION_MESSAGE]);
        $this->actAsUser(User::factory()->hr()->create())->putJson($this->buildDecisionUrl($otherId))->assertForbidden()->assertExactJson(['message' => TimekeepingDecisionAccess::NOT_PERMITTED_MESSAGE]);

        $this->assertSame(0, OvertimeRequest::where('status', OvertimeRequest::STATUS_APPROVED)->count());
    }

    public function test_a_head_cannot_decide_overtime_about_their_own_time_record(): void
    {
        $headUser = User::factory()->hr()->create();
        $headEmployee = $this->createScheduledEmployee(['user_id' => $headUser->id]);
        $department = Department::factory()->create(['head_employee_id' => $headEmployee->id]);
        $headEmployee->forceFill(['department_id' => $department->id])->save();
        $overtimeId = $this->createOvertimeAsAdmin(['employee_id' => $headEmployee->id]);

        $this->actAsUser($headUser)->putJson($this->buildDecisionUrl($overtimeId))
            ->assertForbidden()
            ->assertExactJson(['message' => TimekeepingDecisionAccess::SUBJECT_DECISION_MESSAGE]);
    }

    public function test_a_rejected_request_cannot_be_decided_again(): void
    {
        $overtimeId = $this->createOvertimeAsAdmin();
        $secondAdmin = User::factory()->admin()->create(['email' => 'second@admin.test']);

        $this->actAsUser($secondAdmin)->putJson($this->buildDecisionUrl($overtimeId, 'reject'))->assertOk()->assertJsonPath('overtime_request.status', OvertimeRequest::STATUS_REJECTED);
        $this->actAsUser($secondAdmin)->putJson($this->buildDecisionUrl($overtimeId))->assertUnprocessable()->assertExactJson(['message' => TimeCorrectionController::NOT_PENDING_MESSAGE]);

        $this->assertSame([OvertimeRequestEvent::ACTION_CREATE, OvertimeRequestEvent::ACTION_REJECT], OvertimeRequestEvent::orderBy('id')->pluck('action')->all());
    }

    public function test_two_approved_requests_of_a_date_add_up_but_stay_capped_by_the_actual_overtime(): void
    {
        $this->logTap($this->employee, '2030-09-03 07:30:00');
        $this->logTap($this->employee, '2030-09-03 19:00:00');
        $firstId = $this->actAsHr()->postJson(self::OVERTIME_REQUESTS_URL, $this->buildOvertimePayload(['hours' => '1']))->assertCreated()->json('overtime_request.id');
        $secondId = $this->actAsHr()->postJson(self::OVERTIME_REQUESTS_URL, $this->buildOvertimePayload(['hours' => '1']))->assertCreated()->json('overtime_request.id');
        $this->assertSame(0, $this->readRecord($this->employee, '2030-09-03')['overtime_minutes']);

        $this->actAsAdmin()->putJson($this->buildDecisionUrl($firstId))->assertOk();
        $this->assertSame(60, $this->readRecord($this->employee, '2030-09-03')['overtime_minutes']);
        $this->actAsAdmin()->putJson($this->buildDecisionUrl($secondId))->assertOk();

        $this->assertSame(120, $this->readRecord($this->employee, '2030-09-03')['overtime_minutes']);
    }

    public function test_hours_convert_to_minutes_half_up(): void
    {
        $this->logTap($this->employee, '2030-09-03 07:30:00');
        $this->logTap($this->employee, '2030-09-03 19:00:00');
        $overtimeId = $this->actAsHr()->postJson(self::OVERTIME_REQUESTS_URL, $this->buildOvertimePayload(['hours' => '1.33']))->assertCreated()->json('overtime_request.id');

        $this->actAsAdmin()->putJson($this->buildDecisionUrl($overtimeId))->assertOk();

        $this->assertSame(80, OvertimeRequest::findOrFail($overtimeId)->countMinutes());
        $this->assertSame(80, $this->readRecord($this->employee, '2030-09-03')['overtime_minutes']);
    }
}
