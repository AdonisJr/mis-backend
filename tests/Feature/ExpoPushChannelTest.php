<?php

namespace Tests\Feature;

use App\Jobs\CheckExpoPushReceipts;
use App\Models\AttendanceScan;
use App\Models\PushToken;
use App\Models\User;
use App\Notifications\AttendanceScanNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\InteractsWithAttendance;
use Tests\Feature\Concerns\InteractsWithExpoPush;
use Tests\TestCase;

class ExpoPushChannelTest extends TestCase
{
    use InteractsWithAttendance;
    use InteractsWithExpoPush;
    use RefreshDatabase;

    private const MESSAGE_KEYS = ['to', 'title', 'body', 'sound', 'data'];

    private const ERROR_TICKET = ['status' => 'error', 'message' => 'Too many', 'details' => ['error' => 'MessageRateExceeded']];

    private const DEAD_TICKET = ['status' => 'error', 'message' => 'Gone', 'details' => ['error' => 'DeviceNotRegistered']];

    private User $parent;

    private AttendanceScan $scan;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Queue::fake([CheckExpoPushReceipts::class]);
        $this->parent = User::factory()->parentAccount()->create();
        $schoolYear = $this->createActiveSchoolYear();
        $student = $this->enrollStudent($this->createJhsSection($schoolYear));
        $attendance = $this->createAttendance($student, $schoolYear, self::MONDAY);
        $this->scan = AttendanceScan::factory()->create(['student_attendance_id' => $attendance->id]);
    }

    private function createToken(string $token): PushToken
    {
        return PushToken::factory()->for($this->parent)->create(['token' => $token]);
    }

    private function sendNotification(): void
    {
        $this->parent->notifyNow(new AttendanceScanNotification($this->scan));
    }

    public function test_every_token_gets_one_message_in_one_request(): void
    {
        $this->createToken(self::DEVICE_A);
        $this->createToken(self::DEVICE_B);
        $this->fakeExpoTickets([['status' => 'ok', 'id' => 'ticket-a'], ['status' => 'ok', 'id' => 'ticket-b']]);

        $this->sendNotification();

        $storedId = DatabaseNotification::firstOrFail()->id;
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($storedId) {
            $messages = $request->data();

            return $request->url() === config('services.expo.push_url')
                && ! $request->hasHeader('Authorization')
                && count($messages) === 2
                && array_keys($messages[0]) === self::MESSAGE_KEYS
                && $messages[0]['to'] === self::DEVICE_A
                && $messages[1]['to'] === self::DEVICE_B
                && $messages[0]['data']['notification_id'] === $storedId;
        });
    }

    public function test_no_tokens_keeps_the_inbox_row_and_sends_nothing(): void
    {
        $this->sendNotification();

        $this->assertSame(1, DatabaseNotification::count());
        Http::assertNothingSent();
    }

    public function test_a_device_not_registered_ticket_deletes_only_that_token(): void
    {
        $keptToken = $this->createToken(self::DEVICE_A);
        $this->createToken(self::DEVICE_B);
        $this->fakeExpoTickets([['status' => 'ok', 'id' => 'ticket-a'], self::DEAD_TICKET]);

        $this->sendNotification();

        $this->assertSame([$keptToken->id], PushToken::pluck('id')->all());
    }

    public function test_ok_tickets_queue_one_delayed_receipt_check(): void
    {
        $this->freezeTime();
        $firstToken = $this->createToken(self::DEVICE_A);
        $this->fakeExpoTickets([['status' => 'ok', 'id' => 'ticket-a']]);

        $this->sendNotification();

        Queue::assertPushed(CheckExpoPushReceipts::class, 1);
        Queue::assertPushed(CheckExpoPushReceipts::class, fn (CheckExpoPushReceipts $job) => $job->ticketTokenIds === ['ticket-a' => $firstToken->id]
            && $job->delay->equalTo(now()->addMinutes(15)));
    }

    public function test_other_ticket_errors_are_logged_without_the_token_string(): void
    {
        $pushToken = $this->createToken(self::DEVICE_A);
        $this->fakeExpoTickets([self::ERROR_TICKET]);
        Log::shouldReceive('warning')->once()->with('Expo push tickets reported errors', ['failures' => [['push_token_id' => $pushToken->id, 'error' => 'MessageRateExceeded']]]);

        $this->sendNotification();

        $this->assertSame(1, PushToken::count());
        Queue::assertNotPushed(CheckExpoPushReceipts::class);
    }

    public function test_the_access_token_is_sent_as_a_bearer_header(): void
    {
        config(['services.expo.access_token' => 'expo-test-access']);
        $this->createToken(self::DEVICE_A);
        $this->fakeExpoTickets([['status' => 'ok', 'id' => 'ticket-a']]);

        $this->sendNotification();

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer expo-test-access'));
    }

    public function test_an_http_failure_propagates_so_the_queue_records_it(): void
    {
        $this->createToken(self::DEVICE_A);
        Http::fake([config('services.expo.push_url') => Http::response([], 500)]);

        $this->expectException(RequestException::class);

        $this->sendNotification();
    }

    public function test_a_response_without_data_logs_one_warning_and_deletes_nothing(): void
    {
        $this->createToken(self::DEVICE_A);
        Http::fake([config('services.expo.push_url') => Http::response(['errors' => [['code' => 'INTERNAL']]])]);
        Log::shouldReceive('warning')->once()->with('Expo push send returned an unexpected ticket count', ['user_id' => $this->parent->id, 'messages' => 1, 'tickets' => 0]);

        $this->sendNotification();

        $this->assertSame(1, PushToken::count());
        Queue::assertNotPushed(CheckExpoPushReceipts::class);
    }
}
