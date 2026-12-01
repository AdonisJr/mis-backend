<?php

namespace App\Notifications;

use App\Jobs\CheckExpoPushReceipts;
use App\Models\PushToken;
use App\Models\User;
use App\Support\ExpoPushClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class ExpoPushChannel
{
    public function __construct(private readonly ExpoPushClient $pushClient) {}

    public function send(User $notifiable, AttendanceScanNotification $notification): void
    {
        $pushTokens = $notifiable->pushTokens()->get();

        if ($pushTokens->isEmpty()) {
            return;
        }

        $messages = $pushTokens
            ->map(fn (PushToken $pushToken) => ['to' => $pushToken->token, ...$notification->toExpoPush($notifiable)])
            ->all();
        $tickets = $this->pushClient->sendMessages($messages);

        if (count($tickets) !== $pushTokens->count()) {
            Log::warning('Expo push send returned an unexpected ticket count', [
                'user_id' => $notifiable->id,
                'messages' => count($messages),
                'tickets' => count($tickets),
            ]);

            return;
        }

        $this->applyTickets($pushTokens, $tickets);
    }

    /**
     * @param  Collection<int, PushToken>  $pushTokens
     * @param  list<array<string, mixed>>  $tickets
     */
    private function applyTickets(Collection $pushTokens, array $tickets): void
    {
        $receiptTokenIds = [];
        $deadTokenIds = [];
        $failures = [];

        foreach ($pushTokens->values() as $index => $pushToken) {
            $ticket = $tickets[$index];

            match (ExpoPushClient::classifyResult($ticket)) {
                ExpoPushClient::RESULT_OK => $receiptTokenIds[$ticket['id']] = $pushToken->id,
                ExpoPushClient::RESULT_DEVICE_NOT_REGISTERED => $deadTokenIds[] = $pushToken->id,
                default => $failures[] = ['push_token_id' => $pushToken->id, 'error' => ExpoPushClient::readError($ticket)],
            };
        }

        PushToken::whereKey($deadTokenIds)->delete();

        if ($failures !== []) {
            Log::warning('Expo push tickets reported errors', ['failures' => $failures]);
        }

        $this->queueReceiptCheck($receiptTokenIds);
    }

    /** @param  array<string, int>  $receiptTokenIds */
    private function queueReceiptCheck(array $receiptTokenIds): void
    {
        if ($receiptTokenIds === []) {
            return;
        }

        CheckExpoPushReceipts::dispatch($receiptTokenIds)->delay(now()->addMinutes(config('services.expo.receipt_delay_minutes')));
    }
}
