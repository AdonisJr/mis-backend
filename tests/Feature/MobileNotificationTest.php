<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Factories\DatabaseNotificationFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithAttendance;
use Tests\Feature\Concerns\InteractsWithExpoPush;
use Tests\TestCase;

class MobileNotificationTest extends TestCase
{
    use InteractsWithAttendance;
    use InteractsWithExpoPush;
    use RefreshDatabase;

    private const LIST_KEYS = ['notifications', 'unread_count', 'meta'];

    private const NOTIFICATION_KEYS = ['id', 'title', 'body', 'data', 'read_at', 'created_at'];

    private const DATA_KEYS = ['notification_id', 'student_id', 'date', 'scan_id'];

    private const UNKNOWN_ID = '00000000-0000-4000-8000-000000000099';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideMissingNotificationIds(): array
    {
        return [
            'unknown uuid' => [self::UNKNOWN_ID],
            'not a uuid' => ['abc'],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createNotification(User $user, array $overrides = []): DatabaseNotification
    {
        return DatabaseNotificationFactory::new()->for($user, 'notifiable')->create($overrides);
    }

    private function createStudentUser(): User
    {
        return User::factory()->studentAccount()->create();
    }

    private function buildReadUrl(string $notificationId): string
    {
        return self::NOTIFICATIONS_URL.'/'.$notificationId.'/read';
    }

    public function test_a_student_lists_only_own_notifications_newest_first(): void
    {
        $student = $this->createStudentUser();
        $oldest = $this->createNotification($student, ['created_at' => '2030-09-02 07:00:00']);
        $newest = $this->createNotification($student, ['created_at' => '2030-09-02 09:00:00']);
        $middle = $this->createNotification($student, ['created_at' => '2030-09-02 08:00:00']);
        $this->createNotification($this->createStudentUser());

        $listResponse = $this->withToken($this->createMobileToken($student))->getJson(self::NOTIFICATIONS_URL)->assertOk();

        $this->assertSame(self::LIST_KEYS, array_keys($listResponse->json()));
        $this->assertSame([$newest->id, $middle->id, $oldest->id], array_column($listResponse->json('notifications'), 'id'));
        $this->assertSame(self::NOTIFICATION_KEYS, array_keys($listResponse->json('notifications.0')));
        $this->assertSame(self::DATA_KEYS, array_keys($listResponse->json('notifications.0.data')));
        $this->assertSame(3, $listResponse->json('unread_count'));
    }

    public function test_the_list_is_paginated_by_15(): void
    {
        $student = $this->createStudentUser();
        DatabaseNotificationFactory::new()->count(16)->for($student, 'notifiable')->create();
        $mobileToken = $this->createMobileToken($student);

        $firstPage = $this->withToken($mobileToken)->getJson(self::NOTIFICATIONS_URL)->assertOk();
        $secondPage = $this->withToken($mobileToken)->getJson(self::NOTIFICATIONS_URL.'?page=2')->assertOk();

        $this->assertCount(15, $firstPage->json('notifications'));
        $this->assertSame(['current_page' => 1, 'last_page' => 2, 'per_page' => 15, 'total' => 16], $firstPage->json('meta'));
        $this->assertCount(1, $secondPage->json('notifications'));
    }

    public function test_the_unread_filter_keeps_the_unread_count_for_all_rows(): void
    {
        $student = $this->createStudentUser();
        $unread = $this->createNotification($student);
        DatabaseNotificationFactory::new()->read()->count(2)->for($student, 'notifiable')->create();

        $listResponse = $this->withToken($this->createMobileToken($student))->getJson(self::NOTIFICATIONS_URL.'?unread=1')->assertOk();

        $this->assertSame([$unread->id], array_column($listResponse->json('notifications'), 'id'));
        $this->assertSame(1, $listResponse->json('unread_count'));
        $this->assertSame(1, $listResponse->json('meta.total'));
    }

    public function test_a_non_boolean_unread_filter_returns_422(): void
    {
        $this->withToken($this->createMobileToken($this->createStudentUser()))->getJson(self::NOTIFICATIONS_URL.'?unread=maybe')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['unread']);
    }

    public function test_marking_one_read_sets_read_at_and_lowers_the_count(): void
    {
        $student = $this->createStudentUser();
        $notification = $this->createNotification($student);
        $this->createNotification($student);

        $readResponse = $this->withToken($this->createMobileToken($student))->putJson($this->buildReadUrl($notification->id))->assertOk();

        $this->assertSame(['notification', 'unread_count'], array_keys($readResponse->json()));
        $this->assertNotNull($readResponse->json('notification.read_at'));
        $this->assertSame(1, $readResponse->json('unread_count'));
        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_marking_an_already_read_row_keeps_its_read_at(): void
    {
        $student = $this->createStudentUser();
        $notification = $this->createNotification($student, ['read_at' => '2030-09-02 07:00:00']);

        $this->withToken($this->createMobileToken($student))->putJson($this->buildReadUrl($notification->id))->assertOk();

        $this->assertSame('2030-09-02 07:00:00', $notification->fresh()->read_at->format('Y-m-d H:i:s'));
    }

    public function test_another_users_notification_returns_404_and_stays_unread(): void
    {
        $owner = $this->createStudentUser();
        $notification = $this->createNotification($owner);

        $this->withToken($this->createMobileToken($this->createStudentUser()))->putJson($this->buildReadUrl($notification->id))->assertNotFound();

        $this->assertNull($notification->fresh()->read_at);
    }

    #[DataProvider('provideMissingNotificationIds')]
    public function test_a_missing_notification_returns_404(string $notificationId): void
    {
        $this->withToken($this->createMobileToken($this->createStudentUser()))->putJson($this->buildReadUrl($notificationId))->assertNotFound();
    }

    public function test_read_all_clears_only_the_callers_unread_rows(): void
    {
        $student = $this->createStudentUser();
        $other = $this->createStudentUser();
        $this->createNotification($student);
        $this->createNotification($student);
        $this->createNotification($other);

        $this->withToken($this->createMobileToken($student))->putJson(self::NOTIFICATIONS_URL.'/read-all')
            ->assertOk()
            ->assertExactJson(['unread_count' => 0]);

        $this->assertSame(0, $student->unreadNotifications()->count());
        $this->assertSame(1, $other->unreadNotifications()->count());
    }

    public function test_a_parent_lists_own_notifications(): void
    {
        $parent = User::factory()->parentAccount()->create();
        $notification = $this->createNotification($parent);

        $listResponse = $this->withToken($this->createMobileToken($parent))->getJson(self::NOTIFICATIONS_URL)->assertOk();

        $this->assertSame([$notification->id], array_column($listResponse->json('notifications'), 'id'));
    }

    public function test_a_user_who_must_change_the_password_gets_the_gate_403(): void
    {
        $mobileToken = $this->createMobileToken(User::factory()->parentAccount()->mustChangePassword()->create());

        $this->withToken($mobileToken)->getJson(self::NOTIFICATIONS_URL)->assertForbidden()->assertExactJson(self::GATE_BODY);
        $this->withToken($mobileToken)->putJson(self::NOTIFICATIONS_URL.'/read-all')->assertForbidden()->assertExactJson(self::GATE_BODY);
    }

    public function test_guests_get_401(): void
    {
        $this->getJson(self::NOTIFICATIONS_URL)->assertUnauthorized()->assertExactJson(self::UNAUTHENTICATED_BODY);
        $this->putJson(self::NOTIFICATIONS_URL.'/read-all')->assertUnauthorized()->assertExactJson(self::UNAUTHENTICATED_BODY);
        $this->putJson($this->buildReadUrl(self::UNKNOWN_ID))->assertUnauthorized()->assertExactJson(self::UNAUTHENTICATED_BODY);
    }
}
