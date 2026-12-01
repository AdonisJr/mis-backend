<?php

namespace App\Jobs;

use App\Models\PushToken;
use App\Support\ExpoPushClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class CheckExpoPushReceipts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** @param  array<string, int>  $ticketTokenIds */
    public function __construct(public readonly array $ticketTokenIds) {}

    public function handle(ExpoPushClient $pushClient): void
    {
        $receipts = $pushClient->fetchReceipts(array_keys($this->ticketTokenIds));
        $deadTokenIds = [];
        $failures = [];

        foreach ($receipts as $ticketId => $receipt) {
            if (! isset($this->ticketTokenIds[$ticketId])) {
                continue;
            }

            $pushTokenId = $this->ticketTokenIds[$ticketId];

            match (ExpoPushClient::classifyResult($receipt)) {
                ExpoPushClient::RESULT_OK => null,
                ExpoPushClient::RESULT_DEVICE_NOT_REGISTERED => $deadTokenIds[] = $pushTokenId,
                default => $failures[] = ['push_token_id' => $pushTokenId, 'error' => ExpoPushClient::readError($receipt)],
            };
        }

        PushToken::whereKey($deadTokenIds)->delete();

        if ($failures !== []) {
            Log::warning('Expo push receipts reported errors', ['failures' => $failures]);
        }
    }
}
