<?php

namespace Tests\Feature;

use App\Http\Controllers\TimeCorrectionController;
use App\Http\Requests\StoreTimeCorrectionRequest;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDailyRecord;
use App\Models\TimeCorrection;
use App\Models\TimeCorrectionEvent;
use App\Models\User;
use App\Support\TimekeepingDecisionAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithTimekeeping;
use Tests\TestCase;

class TimeCorrectionTest extends TestCase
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
    private function buildCorrectionPayload(array $overrides = []): array
    {
        return ['employee_id' => $this->employee->id, 'date' => '2030-09-03', 'time_in' => '07:30', 'time_out' => '16:30', 'reason' => 'Forgot to tap', ...$overrides];
    }

    private function createCorrectionAsAdmin(array $overrides = []): int
    {
        return $this->actAsAdmin()->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload($overrides))->assertCreated()->json('time_correction.id');
    }

    private function buildApproveUrl(int $correctionId, string $action = 'approve'): string
    {
        return self::TIME_CORRECTIONS_URL.'/'.$correctionId.'/'.$action;
    }

    public function test_create_returns_201_with_the_detail_keys_and_a_create_event(): void
    {
        $createResponse = $this->actAsHr()->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload())->assertCreated();

        $correction = $createResponse->json('time_correction');
        $this->assertSame(['time_correction'], array_keys($createResponse->json()));
        $this->assertSame(self::CORRECTION_DETAIL_KEYS, array_keys($correction));
        $this->assertSame(self::EMPLOYEE_REF_KEYS, array_keys($correction['employee']));
        $this->assertSame(['pending', '2030-09-03', '07:30', '16:30', null, null], [$correction['status'], $correction['date'], $correction['time_in'], $correction['time_out'], $correction['decided_by'], $correction['decided_at']]);
        $this->assertCount(1, $correction['events']);
        $this->assertSame(self::EVENT_KEYS, array_keys($correction['events'][0]));
        $this->assertSame(['create', null, 'pending', ['time_in' => '07:30', 'time_out' => '16:30']], [
            $correction['events'][0]['action'], $correction['events'][0]['from_status'], $correction['events'][0]['to_status'], $correction['events'][0]['payload'],
        ]);
        $this->assertSame($correction['requested_by']['id'], $correction['events'][0]['actor']['id']);
    }

    public function test_a_correction_may_carry_only_a_time_in_or_only_a_time_out(): void
    {
        $this->actAsHr()->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload(['time_out' => null]))->assertCreated()->assertJsonPath('time_correction.time_out', null);
        $this->actAsHr()->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload(['date' => '2030-09-04', 'time_in' => null]))
            ->assertCreated()
            ->assertJsonPath('time_correction.time_in', null)
            ->assertJsonPath('time_correction.events.0.payload', ['time_in' => null, 'time_out' => '16:30']);

        $this->assertSame(['07:30:00', null], [TimeCorrection::orderBy('id')->first()->time_in, TimeCorrection::orderBy('id')->first()->time_out]);
    }

    public function test_create_rejects_invalid_fields_on_the_exact_key(): void
    {
        $invalidPayloads = [
            ['time_in', ['time_in' => null, 'time_out' => null]],
            ['time_out', ['time_in' => null, 'time_out' => null]],
            ['date', ['date' => '2030-09-21']],
            ['date', ['date' => '03/09/2030']],
            ['reason', ['reason' => '']],
            ['reason', ['reason' => str_repeat('A', 501)]],
            ['time_in', ['time_in' => '7:30']],
            ['employee_id', ['employee_id' => self::MISSING_ID]],
        ];

        foreach ($invalidPayloads as [$errorKey, $overrides]) {
            $this->actAsHr()->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload($overrides))->assertUnprocessable()->assertJsonValidationErrors([$errorKey]);
        }

        foreach (['16:30', '08:00'] as $timeOut) {
            $this->actAsHr()->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload(['time_in' => '16:30', 'time_out' => $timeOut]))
                ->assertUnprocessable()
                ->assertJsonPath('errors.time_out.0', StoreTimeCorrectionRequest::TIME_OUT_MESSAGE);
        }

        $this->assertSame(0, TimeCorrection::count());
    }

    public function test_a_second_pending_correction_for_the_same_employee_and_date_is_refused_until_the_first_is_decided(): void
    {
        $firstId = $this->createCorrectionAsAdmin();

        $this->actAsHr()->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload())
            ->assertUnprocessable()
            ->assertJsonPath('errors.date.0', StoreTimeCorrectionRequest::PENDING_EXISTS_MESSAGE);

        $this->actAsUser(User::factory()->admin()->create(['email' => 'second@admin.test']))->putJson($this->buildApproveUrl($firstId, 'reject'))->assertOk();
        $this->actAsHr()->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload())->assertCreated();
    }

    public function test_list_returns_the_keys_newest_date_first_with_filters_meta_and_can_decide(): void
    {
        $otherEmployee = $this->createScheduledEmployee();
        $this->createCorrectionAsAdmin(['date' => '2030-09-02']);
        $this->createCorrectionAsAdmin(['date' => '2030-09-04']);
        $this->createCorrectionAsAdmin(['date' => '2030-09-03', 'employee_id' => $otherEmployee->id]);

        $listResponse = $this->actAsHr()->getJson(self::TIME_CORRECTIONS_URL)->assertOk();

        $this->assertSame(['time_corrections', 'meta'], array_keys($listResponse->json()));
        $this->assertSame(self::CORRECTION_KEYS, array_keys($listResponse->json('time_corrections.0')));
        $this->assertSame(['2030-09-04', '2030-09-03', '2030-09-02'], array_column($listResponse->json('time_corrections'), 'date'));
        $this->assertSame(self::PAGE_META_KEYS, array_keys($listResponse->json('meta')));
        $this->assertSame([false, false, false], array_column($listResponse->json('time_corrections'), 'can_decide'));
        $this->assertSame([true], array_values(array_unique(array_column($this->actAsUser(User::factory()->admin()->create(['email' => 'viewer@admin.test']))->getJson(self::TIME_CORRECTIONS_URL.'?employee_id='.$otherEmployee->id)->json('time_corrections'), 'can_decide'))));
        $this->actAsHr()->getJson(self::TIME_CORRECTIONS_URL.'?employee_id='.$this->employee->id)->assertOk()->assertJsonCount(2, 'time_corrections');
        $this->actAsHr()->getJson(self::TIME_CORRECTIONS_URL.'?date_from=2030-09-03&date_to=2030-09-03')->assertOk()->assertJsonCount(1, 'time_corrections');
        $this->actAsHr()->getJson(self::TIME_CORRECTIONS_URL.'?status=approved')->assertOk()->assertJsonCount(0, 'time_corrections');
        $this->actAsHr()->getJson(self::TIME_CORRECTIONS_URL.'?status=bogus')->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_show_returns_the_detail_with_events_and_404_for_an_unknown_id(): void
    {
        $correctionId = $this->createCorrectionAsAdmin();

        $showResponse = $this->actAsHr()->getJson(self::TIME_CORRECTIONS_URL.'/'.$correctionId)->assertOk();

        $this->assertSame(self::CORRECTION_DETAIL_KEYS, array_keys($showResponse->json('time_correction')));
        $this->assertCount(1, $showResponse->json('time_correction.events'));
        $this->actAsHr()->getJson(self::TIME_CORRECTIONS_URL.'/'.self::MISSING_ID)->assertNotFound();
    }

    public function test_an_admin_approves_and_the_event_holds_the_times_derived_from_the_current_taps(): void
    {
        $this->logTap($this->employee, '2030-09-03 08:00:00');
        $this->logTap($this->employee, '2030-09-03 16:30:00');
        $correctionId = $this->actAsHr()->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload(['time_in' => '07:30', 'time_out' => null]))->assertCreated()->json('time_correction.id');
        $this->assertSame(0, EmployeeDailyRecord::count());
        $adminId = User::factory()->admin()->create()->id;

        $approveResponse = $this->actAsUser(User::find($adminId))->putJson($this->buildApproveUrl($correctionId))->assertOk();

        $correction = $approveResponse->json('time_correction');
        $this->assertSame(['approved', $adminId], [$correction['status'], $correction['decided_by']['id']]);
        $this->assertNotNull($correction['decided_at']);
        $this->assertCount(2, $correction['events']);
        $this->assertSame(['approve', 'pending', 'approved'], [$correction['events'][1]['action'], $correction['events'][1]['from_status'], $correction['events'][1]['to_status']]);
        $this->assertSame(['before' => ['first_in' => '08:00:00', 'last_out' => '16:30:00'], 'after' => ['time_in' => '07:30', 'time_out' => null]], $correction['events'][1]['payload']);
        $this->assertSame(['07:30:00', true], [$this->readRecord($this->employee, '2030-09-03')['first_in'], $this->readRecord($this->employee, '2030-09-03')['is_corrected']]);
    }

    public function test_the_head_of_the_employees_department_approves(): void
    {
        $headUser = $this->createHeadUser($this->employee);
        $correctionId = $this->createCorrectionAsAdmin();

        $this->actAsUser($headUser)->putJson($this->buildApproveUrl($correctionId))
            ->assertOk()
            ->assertJsonPath('time_correction.status', TimeCorrection::STATUS_APPROVED)
            ->assertJsonPath('time_correction.decided_by.id', $headUser->id);
    }

    public function test_an_hr_user_who_is_not_the_head_and_a_head_elsewhere_or_a_separated_head_are_refused(): void
    {
        $correctionId = $this->createCorrectionAsAdmin();
        $refusedBody = ['message' => TimekeepingDecisionAccess::NOT_PERMITTED_MESSAGE];
        $this->actAsUser(User::factory()->hr()->create())->putJson($this->buildApproveUrl($correctionId))->assertForbidden()->assertExactJson($refusedBody);

        $headElsewhere = $this->createHeadUser($this->createScheduledEmployee());
        $this->actAsUser($headElsewhere)->putJson($this->buildApproveUrl($correctionId))->assertForbidden()->assertExactJson($refusedBody);

        $separatedHead = $this->createHeadUser($this->employee);
        Employee::where('user_id', $separatedHead->id)->update(['employment_status' => Employee::STATUS_SEPARATED, 'separation_date' => '2030-08-31']);
        $this->actAsUser($separatedHead)->putJson($this->buildApproveUrl($correctionId, 'reject'))->assertForbidden()->assertExactJson($refusedBody);

        $this->assertSame(TimeCorrection::STATUS_PENDING, TimeCorrection::findOrFail($correctionId)->status);
    }

    public function test_the_user_who_entered_the_request_cannot_decide_it_even_as_admin(): void
    {
        $adminUser = User::factory()->admin()->create();
        $correctionId = $this->actAsUser($adminUser)->postJson(self::TIME_CORRECTIONS_URL, $this->buildCorrectionPayload())->assertCreated()->json('time_correction.id');

        $this->actAsUser($adminUser)->putJson($this->buildApproveUrl($correctionId))
            ->assertForbidden()
            ->assertExactJson(['message' => TimekeepingDecisionAccess::SELF_DECISION_MESSAGE]);

        $this->assertSame(TimeCorrection::STATUS_PENDING, TimeCorrection::findOrFail($correctionId)->status);
    }

    public function test_a_head_cannot_decide_a_request_about_their_own_time_record(): void
    {
        $headUser = User::factory()->hr()->create();
        $headEmployee = $this->createScheduledEmployee(['user_id' => $headUser->id]);
        $department = Department::factory()->create(['head_employee_id' => $headEmployee->id]);
        $headEmployee->forceFill(['department_id' => $department->id])->save();
        $correctionId = $this->createCorrectionAsAdmin(['employee_id' => $headEmployee->id]);

        $this->actAsUser($headUser)->putJson($this->buildApproveUrl($correctionId))
            ->assertForbidden()
            ->assertExactJson(['message' => TimekeepingDecisionAccess::SUBJECT_DECISION_MESSAGE]);
    }

    public function test_a_decided_request_cannot_be_decided_again_and_leaves_one_decision_event(): void
    {
        $correctionId = $this->createCorrectionAsAdmin();
        $secondAdmin = User::factory()->admin()->create(['email' => 'second@admin.test']);

        $this->actAsUser($secondAdmin)->putJson($this->buildApproveUrl($correctionId, 'reject'))->assertOk()->assertJsonPath('time_correction.status', TimeCorrection::STATUS_REJECTED);
        $this->actAsUser($secondAdmin)->putJson($this->buildApproveUrl($correctionId))->assertUnprocessable()->assertExactJson(['message' => TimeCorrectionController::NOT_PENDING_MESSAGE]);

        $this->assertSame([TimeCorrectionEvent::ACTION_CREATE, TimeCorrectionEvent::ACTION_REJECT], TimeCorrectionEvent::orderBy('id')->pluck('action')->all());
    }

    public function test_a_teacher_who_heads_a_department_is_stopped_at_the_route_group(): void
    {
        $teacherHead = User::factory()->teacher()->create();
        $teacherEmployee = Employee::factory()->linkedTo($teacherHead)->create();
        $department = Department::factory()->create(['head_employee_id' => $teacherEmployee->id]);
        $this->employee->forceFill(['department_id' => $department->id])->save();
        $correctionId = $this->createCorrectionAsAdmin();

        $this->actAsUser($teacherHead)->putJson($this->buildApproveUrl($correctionId))->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }
}
