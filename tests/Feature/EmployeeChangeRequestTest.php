<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\EmployeeChangeRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithSelfService;
use Tests\TestCase;

class EmployeeChangeRequestTest extends TestCase
{
    use InteractsWithSelfService;
    use RefreshDatabase;

    private const MY_REQUESTS_URL = self::ME_URL.'/change-requests';

    private const HR_REQUESTS_URL = self::HR_URL.'/change-requests';

    private User $employeeUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employeeUser = $this->createSelfServiceUser(['contact' => '09170000000', 'address' => 'Old Street']);
    }

    /** @param  array<string, mixed>  $requestedValues */
    private function fileRequest(array $requestedValues = ['contact' => '09171111111']): int
    {
        return $this->actAsUser($this->employeeUser)->postJson(self::MY_REQUESTS_URL, ['requested_values' => $requestedValues, 'reason' => 'Moved'])->assertCreated()->json('change_request.id');
    }

    public function test_filing_returns_the_detail_keys_an_event_and_audit_names_only(): void
    {
        $createResponse = $this->actAsUser($this->employeeUser)
            ->postJson(self::MY_REQUESTS_URL, ['requested_values' => ['contact' => '09171111111', 'address' => 'Old Street'], 'reason' => 'Moved'])
            ->assertCreated();

        $changeRequest = $createResponse->json('change_request');
        $this->assertSame(self::CHANGE_REQUEST_DETAIL_KEYS, array_keys($changeRequest));
        $this->assertSame(['contact' => '09171111111'], $changeRequest['requested_values']);
        $this->assertSame(['contact' => '09170000000'], $changeRequest['current_values']);
        $this->assertSame(['pending', true, false, $this->employeeUser->id], [$changeRequest['status'], $changeRequest['can_cancel'], $changeRequest['can_decide'], $changeRequest['requested_by']['id']]);
        $this->assertSame(['create', null, 'pending', ['fields' => ['contact']]], [
            $changeRequest['events'][0]['action'], $changeRequest['events'][0]['from_status'], $changeRequest['events'][0]['to_status'], $changeRequest['events'][0]['payload'],
        ]);
        $auditLog = EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_CHANGE_REQUEST_FILED)->firstOrFail();
        $this->assertSame(['contact'], $auditLog->changed_fields);
        $this->assertStringNotContainsString('09171111111', json_encode($auditLog->toArray()));
    }

    public function test_unchanged_values_are_422(): void
    {
        $this->actAsUser($this->employeeUser)->postJson(self::MY_REQUESTS_URL, ['requested_values' => ['contact' => '09170000000']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.requested_values.0', EmployeeChangeRequest::UNCHANGED_MESSAGE);
    }

    public function test_second_pending_request_is_422(): void
    {
        $this->fileRequest();

        $this->actAsUser($this->employeeUser)->postJson(self::MY_REQUESTS_URL, ['requested_values' => ['address' => 'New Street']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.requested_values.0', EmployeeChangeRequest::PENDING_EXISTS_MESSAGE);
        $this->assertSame(1, EmployeeChangeRequest::count());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function provideInvalidBodies(): array
    {
        return [
            'empty values' => [['requested_values' => []], 'requested_values'],
            'bank account key' => [['requested_values' => ['bank_account_no' => '123456789012']], 'requested_values'],
            'bad email' => [['requested_values' => ['personal_email' => 'not-an-email']], 'requested_values.personal_email'],
            'address too long' => [['requested_values' => ['address' => str_repeat('a', 501)]], 'requested_values.address'],
        ];
    }

    /** @param  array<string, mixed>  $invalidBody */
    #[DataProvider('provideInvalidBodies')]
    public function test_store_validation(array $invalidBody, string $errorKey): void
    {
        $this->actAsUser($this->employeeUser)->postJson(self::MY_REQUESTS_URL, $invalidBody)->assertUnprocessable()->assertJsonValidationErrors($errorKey);
        $this->assertSame(0, EmployeeChangeRequest::count());
    }

    public function test_hr_approval_writes_the_record_audits_and_notifies(): void
    {
        $requestId = $this->fileRequest();

        $approveResponse = $this->actAsHr()->putJson(self::HR_REQUESTS_URL.'/'.$requestId.'/approve')->assertOk();

        $this->assertSame(['approved', false], [$approveResponse->json('change_request.status'), $approveResponse->json('change_request.can_decide')]);
        $this->assertSame('approve', collect($approveResponse->json('change_request.events'))->last()['action']);
        $this->assertSame('09171111111', $this->employeeUser->employee->refresh()->contact);
        $this->assertDatabaseHas('employee_audit_logs', ['action' => EmployeeAuditLog::ACTION_CHANGE_REQUEST_APPROVED]);
        $notification = $this->employeeUser->notifications()->firstOrFail();
        $this->assertSame(['change_request', $requestId, 'approved', 'Request approved'], [$notification->data['kind'], $notification->data['subject_id'], $notification->data['status'], $notification->data['title']]);
        $this->assertStringStartsWith('Your personal data change request of ', $notification->data['body']);
    }

    public function test_hr_rejection_keeps_the_record_and_notifies(): void
    {
        $requestId = $this->fileRequest();

        $this->actAsHr()->putJson(self::HR_REQUESTS_URL.'/'.$requestId.'/reject')->assertOk()->assertJsonPath('change_request.status', 'rejected');

        $this->assertSame('09170000000', $this->employeeUser->employee->refresh()->contact);
        $this->assertDatabaseHas('employee_audit_logs', ['action' => EmployeeAuditLog::ACTION_CHANGE_REQUEST_REJECTED]);
        $this->assertSame('rejected', $this->employeeUser->notifications()->firstOrFail()->data['status']);
    }

    public function test_cancel_marks_it_cancelled_without_a_notification(): void
    {
        $requestId = $this->fileRequest();

        $this->actAsUser($this->employeeUser)->putJson(self::MY_REQUESTS_URL.'/'.$requestId.'/cancel')
            ->assertOk()
            ->assertJsonPath('change_request.status', 'cancelled')
            ->assertJsonPath('change_request.can_cancel', false);

        $this->assertNotNull(EmployeeChangeRequest::findOrFail($requestId)->cancelled_at);
        $this->assertDatabaseHas('employee_audit_logs', ['action' => EmployeeAuditLog::ACTION_CHANGE_REQUEST_CANCELLED]);
        $this->assertSame(0, $this->employeeUser->notifications()->count());
    }

    public function test_cancelling_a_decided_request_is_422(): void
    {
        $decidedRequest = EmployeeChangeRequest::factory()->approved()->create(['employee_id' => $this->employeeUser->employee->id]);

        $this->actAsUser($this->employeeUser)->putJson(self::MY_REQUESTS_URL.'/'.$decidedRequest->id.'/cancel')
            ->assertUnprocessable()
            ->assertExactJson(['message' => EmployeeChangeRequest::NOT_CANCELLABLE_MESSAGE]);
    }

    public function test_another_employees_request_is_404_on_cancel(): void
    {
        $otherRequest = EmployeeChangeRequest::factory()->create();

        $this->actAsUser($this->employeeUser)->putJson(self::MY_REQUESTS_URL.'/'.$otherRequest->id.'/cancel')->assertNotFound();
        $this->assertTrue($otherRequest->refresh()->isPending());
    }

    public function test_hr_cannot_decide_own_change_request(): void
    {
        $hrUser = User::factory()->hr()->create();
        Employee::factory()->linkedTo($hrUser)->create(['contact' => '09170000001']);
        $ownRequestId = $this->actAsUser($hrUser)->postJson(self::MY_REQUESTS_URL, ['requested_values' => ['contact' => '09172222222']])->assertCreated()->json('change_request.id');

        $this->actAsUser($hrUser)->putJson(self::HR_REQUESTS_URL.'/'.$ownRequestId.'/approve')->assertForbidden()->assertExactJson(['message' => EmployeeChangeRequest::SELF_DECISION_MESSAGE]);
        $this->actAsUser($hrUser)->putJson(self::HR_REQUESTS_URL.'/'.$ownRequestId.'/reject')->assertForbidden();
        $this->assertTrue(EmployeeChangeRequest::findOrFail($ownRequestId)->isPending());
        $this->actAsHr()->putJson(self::HR_REQUESTS_URL.'/999999/approve')->assertNotFound();
    }

    public function test_deciding_a_decided_request_is_422(): void
    {
        $requestId = $this->fileRequest();
        $this->actAsHr()->putJson(self::HR_REQUESTS_URL.'/'.$requestId.'/approve')->assertOk();
        $this->employeeUser->employee->forceFill(['contact' => '09173333333'])->save();

        $this->actAsHr()->putJson(self::HR_REQUESTS_URL.'/'.$requestId.'/approve')->assertUnprocessable()->assertExactJson(['message' => EmployeeChangeRequest::NOT_PENDING_MESSAGE]);
        $this->actAsHr()->putJson(self::HR_REQUESTS_URL.'/'.$requestId.'/reject')->assertUnprocessable();
        $this->assertSame('09173333333', $this->employeeUser->employee->refresh()->contact);
    }

    public function test_approval_of_a_separated_employee_is_422(): void
    {
        $requestId = $this->fileRequest();
        $this->employeeUser->employee->forceFill(['employment_status' => Employee::STATUS_SEPARATED])->save();

        $this->actAsHr()->putJson(self::HR_REQUESTS_URL.'/'.$requestId.'/approve')->assertUnprocessable()->assertJsonPath('message', 'A separated employee cannot be edited.');
        $this->assertSame('09170000000', $this->employeeUser->employee->refresh()->contact);
        $this->assertTrue(EmployeeChangeRequest::findOrFail($requestId)->isPending());
    }

    public function test_hr_list_filters_and_shows_can_decide(): void
    {
        $pendingRequest = EmployeeChangeRequest::factory()->create();
        EmployeeChangeRequest::factory()->approved()->create(['employee_id' => $pendingRequest->employee_id]);
        EmployeeChangeRequest::factory()->rejected()->create();

        $listResponse = $this->actAsHr()->getJson(self::HR_REQUESTS_URL.'?status=pending')->assertOk();

        $this->assertSame([$pendingRequest->id], $listResponse->json('change_requests.*.id'));
        $this->assertSame(self::CHANGE_REQUEST_KEYS, array_keys($listResponse->json('change_requests.0')));
        $this->assertTrue($listResponse->json('change_requests.0.can_decide'));
        $this->actAsHr()->getJson(self::HR_REQUESTS_URL.'?employee_id='.$pendingRequest->employee_id)->assertJsonPath('meta.total', 2);
        $this->actAsHr()->getJson(self::HR_REQUESTS_URL.'?status=bogus')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->actAsHr()->getJson(self::HR_REQUESTS_URL.'/'.$pendingRequest->id)->assertOk()->assertJsonPath('change_request.id', $pendingRequest->id);
        $this->actAsHr()->getJson(self::HR_REQUESTS_URL.'/999999')->assertNotFound();
    }

    public function test_own_list_is_newest_first_and_only_mine(): void
    {
        $olderRequest = EmployeeChangeRequest::factory()->cancelled()->create(['employee_id' => $this->employeeUser->employee->id]);
        $newerRequest = EmployeeChangeRequest::factory()->create(['employee_id' => $this->employeeUser->employee->id]);
        EmployeeChangeRequest::factory()->create();

        $listResponse = $this->actAsUser($this->employeeUser)->getJson(self::MY_REQUESTS_URL)->assertOk();

        $this->assertSame([$newerRequest->id, $olderRequest->id], $listResponse->json('change_requests.*.id'));
        $this->assertSame(self::PAGE_META_KEYS, array_keys($listResponse->json('meta')));
    }

    public function test_access_is_role_scoped(): void
    {
        $this->postJson(self::MY_REQUESTS_URL, [])->assertUnauthorized();
        $this->actAsUser($this->employeeUser)->getJson(self::HR_REQUESTS_URL)->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }
}
