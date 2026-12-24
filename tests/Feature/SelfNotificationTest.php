<?php

namespace Tests\Feature;

use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OvertimeRequest;
use App\Models\TimeCorrection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\Feature\Concerns\InteractsWithLeave;
use Tests\Feature\Concerns\InteractsWithSelfService;
use Tests\TestCase;

class SelfNotificationTest extends TestCase
{
    use InteractsWithLeave;
    use InteractsWithSelfService;
    use RefreshDatabase;

    private const NOTIFICATIONS_URL = self::ME_URL.'/notifications';

    private User $employeeUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employeeUser = $this->createSelfServiceUser();
    }

    private function createOwnCorrection(string $date): TimeCorrection
    {
        return TimeCorrection::factory()->create(['employee_id' => $this->employeeUser->employee->id, 'date' => $date]);
    }

    private function decideCorrection(TimeCorrection $correction, string $decision): void
    {
        $this->actAsAdmin()->putJson(self::TIME_CORRECTIONS_URL.'/'.$correction->id.'/'.$decision)->assertOk();
    }

    public function test_list_is_newest_first_with_the_unread_count_and_the_unread_filter(): void
    {
        $firstCorrection = $this->createOwnCorrection('2030-09-02');
        $secondCorrection = $this->createOwnCorrection('2030-09-03');
        $this->decideCorrection($firstCorrection, 'approve');
        $this->travel(1)->minutes();
        $this->decideCorrection($secondCorrection, 'reject');
        $this->employeeUser->notifications()->orderBy('created_at')->firstOrFail()->markAsRead();

        $listResponse = $this->actAsUser($this->employeeUser)->getJson(self::NOTIFICATIONS_URL)->assertOk();

        $this->assertSame(['notifications', 'unread_count', 'meta'], array_keys($listResponse->json()));
        $this->assertSame(self::NOTIFICATION_KEYS, array_keys($listResponse->json('notifications.0')));
        $this->assertSame(['rejected', 'approved'], $listResponse->json('notifications.*.status'));
        $this->assertSame(1, $listResponse->json('unread_count'));
        $this->actAsUser($this->employeeUser)->getJson(self::NOTIFICATIONS_URL.'?unread=1')->assertOk()->assertJsonPath('meta.total', 1);
        $this->actAsUser($this->employeeUser)->getJson(self::NOTIFICATIONS_URL.'?unread=maybe')->assertUnprocessable()->assertJsonValidationErrors('unread');
    }

    public function test_marks_one_read_and_another_users_notification_is_404(): void
    {
        $this->decideCorrection($this->createOwnCorrection('2030-09-02'), 'approve');
        $ownNotification = $this->employeeUser->notifications()->firstOrFail();
        $otherUser = $this->createSelfServiceUser();
        $otherEmployee = $otherUser->employee;
        TimeCorrection::factory()->create(['employee_id' => $otherEmployee->id]);

        $this->actAsUser($otherUser)->putJson(self::NOTIFICATIONS_URL.'/'.$ownNotification->id.'/read')->assertNotFound();
        $this->actAsUser($this->employeeUser)->putJson(self::NOTIFICATIONS_URL.'/not-a-uuid/read')->assertNotFound();
        $readResponse = $this->actAsUser($this->employeeUser)->putJson(self::NOTIFICATIONS_URL.'/'.$ownNotification->id.'/read')->assertOk();

        $this->assertNotNull($readResponse->json('notification.read_at'));
        $this->assertSame(0, $readResponse->json('unread_count'));
    }

    public function test_marks_all_read(): void
    {
        $this->decideCorrection($this->createOwnCorrection('2030-09-02'), 'approve');
        $this->decideCorrection($this->createOwnCorrection('2030-09-03'), 'reject');

        $this->actAsUser($this->employeeUser)->putJson(self::NOTIFICATIONS_URL.'/read-all')->assertOk()->assertExactJson(['unread_count' => 0]);

        $this->assertSame(0, $this->employeeUser->unreadNotifications()->count());
    }

    public function test_admin_decisions_on_a_correction_and_an_overtime_request_notify(): void
    {
        $correction = $this->createOwnCorrection('2030-09-02');
        $overtime = OvertimeRequest::factory()->create(['employee_id' => $this->employeeUser->employee->id, 'date' => '2030-09-03']);

        $this->decideCorrection($correction, 'approve');
        $this->actAsAdmin()->putJson(self::OVERTIME_REQUESTS_URL.'/'.$overtime->id.'/reject')->assertOk();

        $bodies = $this->employeeUser->notifications()->orderBy('created_at')->orderBy('id')->get()->pluck('data.body', 'data.kind');
        $this->assertSame('Your time correction of 2030-09-02 was approved.', $bodies['time_correction']);
        $this->assertSame('Your overtime request of 2030-09-03 was rejected.', $bodies['overtime_request']);
    }

    public function test_leave_reject_notifies_and_cancel_does_not(): void
    {
        $leaveType = LeaveType::factory()->unpaid()->create();
        $rejectedLeave = LeaveRequest::factory()->create(['employee_id' => $this->employeeUser->employee->id, 'leave_type_id' => $leaveType->id, 'start_date' => '2030-09-23', 'end_date' => '2030-09-23']);
        $cancelledLeave = LeaveRequest::factory()->create(['employee_id' => $this->employeeUser->employee->id, 'leave_type_id' => $leaveType->id, 'start_date' => '2030-09-24', 'end_date' => '2030-09-24']);

        $this->actAsAdmin()->putJson(self::LEAVE_REQUESTS_URL.'/'.$rejectedLeave->id.'/reject')->assertOk();
        $this->actAsAdmin()->putJson(self::LEAVE_REQUESTS_URL.'/'.$cancelledLeave->id.'/cancel')->assertOk();

        $notifications = $this->employeeUser->notifications;
        $this->assertCount(1, $notifications);
        $this->assertSame(['leave_request', $rejectedLeave->id, 'Request rejected'], [$notifications[0]->data['kind'], $notifications[0]->data['subject_id'], $notifications[0]->data['title']]);
    }

    public function test_subject_without_login_gets_no_notification(): void
    {
        $loginlessEmployee = $this->createScheduledEmployee();
        $correction = TimeCorrection::factory()->create(['employee_id' => $loginlessEmployee->id, 'date' => '2030-09-02']);

        $this->decideCorrection($correction, 'approve');

        $this->assertSame('approved', $correction->refresh()->status);
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_failing_notification_keeps_the_decision(): void
    {
        Exceptions::fake();
        $this->mock(ChannelManager::class, fn ($channelManager) => $channelManager->shouldReceive('send')->andThrow(new RuntimeException('notification channel down')));
        $correction = $this->createOwnCorrection('2030-09-02');

        $this->actAsAdmin()->putJson(self::TIME_CORRECTIONS_URL.'/'.$correction->id.'/approve')->assertOk()->assertJsonPath('time_correction.status', 'approved');

        $this->assertSame('approved', $correction->refresh()->status);
        Exceptions::assertReported(RuntimeException::class);
    }
}
