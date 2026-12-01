<?php

namespace App\Support;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class ExpoPushClient
{
    public const RESULT_OK = 'ok';

    public const RESULT_DEVICE_NOT_REGISTERED = 'device_not_registered';

    public const RESULT_FAILED = 'failed';

    private const DEVICE_NOT_REGISTERED_ERROR = 'DeviceNotRegistered';

    private const STATUS_OK = 'ok';

    private const REQUEST_TIMEOUT_SECONDS = 10;

    /**
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    public function sendMessages(array $messages): array
    {
        return $this->buildRequest()->post(config('services.expo.push_url'), $messages)->throw()->json('data', []);
    }

    /**
     * @param  list<string>  $ticketIds
     * @return array<string, array<string, mixed>>
     */
    public function fetchReceipts(array $ticketIds): array
    {
        return $this->buildRequest()->post(config('services.expo.receipts_url'), ['ids' => $ticketIds])->throw()->json('data', []);
    }

    /** @param  array<string, mixed>  $pushResult */
    public static function classifyResult(array $pushResult): string
    {
        if (($pushResult['status'] ?? null) === self::STATUS_OK) {
            return self::RESULT_OK;
        }

        if (($pushResult['details']['error'] ?? null) === self::DEVICE_NOT_REGISTERED_ERROR) {
            return self::RESULT_DEVICE_NOT_REGISTERED;
        }

        return self::RESULT_FAILED;
    }

    /** @param  array<string, mixed>  $pushResult */
    public static function readError(array $pushResult): string
    {
        return $pushResult['details']['error'] ?? $pushResult['message'] ?? 'unknown';
    }

    private function buildRequest(): PendingRequest
    {
        $request = Http::acceptJson()->asJson()->timeout(self::REQUEST_TIMEOUT_SECONDS);
        $accessToken = config('services.expo.access_token');

        if (! filled($accessToken)) {
            return $request;
        }

        return $request->withToken($accessToken);
    }
}
