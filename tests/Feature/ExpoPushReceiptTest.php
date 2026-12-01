<?php

namespace Tests\Feature;

use App\Jobs\CheckExpoPushReceipts;
use App\Models\PushToken;
use App\Support\ExpoPushClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Concerns\InteractsWithExpoPush;
use Tests\TestCase;

class ExpoPushReceiptTest extends TestCase
{
    use InteractsWithExpoPush;
    use RefreshDatabase;

    private const OK_RECEIPT = ['status' => 'ok'];

    private PushToken $firstToken;

    private PushToken $secondToken;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->firstToken = PushToken::factory()->create(['token' => self::DEVICE_A]);
        $this->secondToken = PushToken::factory()->create(['token' => self::DEVICE_B]);
    }

    private function runJob(): void
    {
        $ticketTokenIds = ['ticket-a' => $this->firstToken->id, 'ticket-b' => $this->secondToken->id];

        (new CheckExpoPushReceipts($ticketTokenIds))->handle(app(ExpoPushClient::class));
    }

    public function test_a_device_not_registered_receipt_deletes_the_mapped_token(): void
    {
        $this->fakeExpoReceipts(['ticket-a' => self::OK_RECEIPT, 'ticket-b' => ['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']]]);

        $this->runJob();

        $this->assertSame([$this->firstToken->id], PushToken::pluck('id')->all());
    }

    public function test_ok_receipts_change_nothing(): void
    {
        $this->fakeExpoReceipts(['ticket-a' => self::OK_RECEIPT, 'ticket-b' => self::OK_RECEIPT]);

        $this->runJob();

        $this->assertSame(2, PushToken::count());
    }

    public function test_other_receipt_errors_log_one_warning(): void
    {
        $this->fakeExpoReceipts(['ticket-a' => ['status' => 'error', 'message' => 'Rate', 'details' => ['error' => 'MessageRateExceeded']], 'ticket-b' => self::OK_RECEIPT]);
        Log::shouldReceive('warning')->once()->with('Expo push receipts reported errors', ['failures' => [['push_token_id' => $this->firstToken->id, 'error' => 'MessageRateExceeded']]]);

        $this->runJob();

        $this->assertSame(2, PushToken::count());
    }

    public function test_an_empty_receipt_map_deletes_and_logs_nothing(): void
    {
        $this->fakeExpoReceipts([]);
        Log::shouldReceive('warning')->never();

        $this->runJob();

        $this->assertSame(2, PushToken::count());
    }

    public function test_the_receipt_request_carries_the_ticket_ids(): void
    {
        $this->fakeExpoReceipts([]);

        $this->runJob();

        Http::assertSent(fn (Request $request) => $request->url() === config('services.expo.receipts_url') && $request->data() === ['ids' => ['ticket-a', 'ticket-b']]);
    }
}
