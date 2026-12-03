<?php

namespace Tests\Feature;

use App\Http\Controllers\AttendanceController;
use App\Models\AttendanceScan;
use App\Models\SchoolYear;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\User;
use App\Notifications\AttendanceScanNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Feature\Concerns\InteractsWithAttendance;
use Tests\TestCase;

class AttendanceScanNotifyTest extends TestCase
{
    use InteractsWithAttendance;
    use RefreshDatabase;

    private const RELATIONSHIP = 'Mother';

    private SchoolYear $schoolYear;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->schoolYear = $this->createActiveSchoolYear();
        $this->student = $this->enrollStudent($this->createJhsSection($this->schoolYear), ['rfid' => self::UID, 'first_name' => 'Juan', 'middle_name' => null, 'last_name' => 'Dela Cruz']);
    }

    private function linkParent(User $parent): User
    {
        $this->student->parents()->attach($parent->id, ['relationship' => self::RELATIONSHIP]);

        return $parent;
    }

    private function tapAt(string $time): void
    {
        $this->travelToManila(self::MONDAY.' '.$time);
        $this->postScan(['rfid' => self::UID])->assertOk();
    }

    public function test_active_linked_parents_and_the_student_account_are_notified(): void
    {
        Notification::fake();
        $firstParent = $this->linkParent(User::factory()->parentAccount()->create());
        $secondParent = $this->linkParent(User::factory()->parentAccount()->create());
        $unlinkedParent = User::factory()->parentAccount()->create();
        $studentUser = User::factory()->studentAccount($this->student)->create();

        $this->tapAt('07:00:00');

        $scanId = AttendanceScan::firstOrFail()->id;
        foreach ([$firstParent, $secondParent, $studentUser] as $recipient) {
            Notification::assertSentTo($recipient, AttendanceScanNotification::class, fn (AttendanceScanNotification $notification) => $notification->scan->id === $scanId);
        }
        Notification::assertNotSentTo($unlinkedParent, AttendanceScanNotification::class);
    }

    public function test_inactive_accounts_are_skipped(): void
    {
        Notification::fake();
        $activeParent = $this->linkParent(User::factory()->parentAccount()->create());
        $inactiveParent = $this->linkParent(User::factory()->parentAccount()->inactive()->create());
        $inactiveStudentUser = User::factory()->studentAccount($this->student)->inactive()->create();

        $this->tapAt('07:00:00');

        Notification::assertSentTo($activeParent, AttendanceScanNotification::class);
        Notification::assertNotSentTo($inactiveParent, AttendanceScanNotification::class);
        Notification::assertNotSentTo($inactiveStudentUser, AttendanceScanNotification::class);
    }

    public function test_a_parent_who_must_change_the_password_is_still_notified(): void
    {
        Notification::fake();
        $parent = $this->linkParent(User::factory()->parentAccount()->mustChangePassword()->create());

        $this->tapAt('07:00:00');

        Notification::assertSentTo($parent, AttendanceScanNotification::class);
    }

    public function test_a_student_without_an_account_notifies_the_parents_only(): void
    {
        Notification::fake();
        $parent = $this->linkParent(User::factory()->parentAccount()->create());

        $this->tapAt('07:00:00');

        Notification::assertSentTimes(AttendanceScanNotification::class, 1);
        Notification::assertSentTo($parent, AttendanceScanNotification::class);
    }

    public function test_a_debounced_tap_sends_nothing(): void
    {
        Notification::fake();
        $parent = $this->linkParent(User::factory()->parentAccount()->create());

        $this->tapAt('07:00:00');
        $this->tapAt('07:00:59');

        Notification::assertSentToTimes($parent, AttendanceScanNotification::class, 1);
    }

    public function test_in_then_out_sends_two_notifications_with_their_directions(): void
    {
        Notification::fake();
        $parent = $this->linkParent(User::factory()->parentAccount()->create());

        $this->tapAt('07:00:00');
        $this->tapAt('12:00:00');

        $directions = Notification::sent($parent, AttendanceScanNotification::class)->map(fn (AttendanceScanNotification $notification) => $notification->scan->direction)->all();
        $this->assertSame([AttendanceScan::DIRECTION_IN, AttendanceScan::DIRECTION_OUT], $directions);
    }

    public function test_the_notification_is_queued_and_the_tap_does_not_wait_for_it(): void
    {
        Queue::fake();
        $this->linkParent(User::factory()->parentAccount()->create());
        User::factory()->studentAccount($this->student)->create();

        $this->tapAt('07:00:00');

        // two channels for each of the two recipients
        Queue::assertPushed(SendQueuedNotifications::class, 4);
        $this->assertSame(0, DatabaseNotification::count());
        Http::assertNothingSent();
    }

    public function test_a_dispatch_failure_keeps_the_scan_and_the_frozen_response(): void
    {
        $this->linkParent(User::factory()->parentAccount()->create());
        Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('queue down'));
        Log::shouldReceive('error')->once()->withArgs(fn (string $message, array $context) => $message === AttendanceController::DISPATCH_FAILED_LOG && $context['reason'] === 'queue down');
        $this->travelToManila(self::MONDAY.' 07:00:00');

        $this->postScan(['rfid' => self::UID])->assertOk()->assertJsonStructure(['student', 'attendance', 'scan'])->assertJsonPath('scan.direction', AttendanceScan::DIRECTION_IN);

        $this->assertSame(1, AttendanceScan::count());
    }

    public function test_the_stored_message_names_the_student_direction_time_and_date(): void
    {
        $parent = $this->linkParent(User::factory()->parentAccount()->create());

        $this->tapAt('07:05:00');
        $this->tapAt('16:30:00');

        $storedBodies = $parent->notifications()->get()->map(fn (DatabaseNotification $notification) => $notification->data['body'])->all();
        $this->assertEqualsCanonicalizing(
            ['Juan Dela Cruz timed IN at 7:05 AM on Sep 2, 2030', 'Juan Dela Cruz timed OUT at 4:30 PM on Sep 2, 2030'],
            $storedBodies,
        );
    }

    public function test_a_failed_inbox_insert_leaves_no_partial_row_and_the_scan_untouched(): void
    {
        $parent = $this->linkParent(User::factory()->parentAccount()->create());
        $attendance = $this->createAttendance($this->student, $this->schoolYear, self::MONDAY);
        $scan = AttendanceScan::factory()->create(['student_attendance_id' => $attendance->id]);
        DatabaseNotification::creating(fn () => throw new RuntimeException('db down'));

        try {
            $parent->notifyNow(new AttendanceScanNotification($scan), ['database']);
            $this->fail('The failed insert must surface so the queue records it.');
        } catch (RuntimeException $exception) {
            $this->assertSame('db down', $exception->getMessage());
        }

        $this->assertSame(0, DatabaseNotification::count());
        $this->assertSame(1, AttendanceScan::count());
        $this->assertSame(['07:00:00', null], [StudentAttendance::firstOrFail()->time_in, StudentAttendance::firstOrFail()->time_out]);
    }
}
