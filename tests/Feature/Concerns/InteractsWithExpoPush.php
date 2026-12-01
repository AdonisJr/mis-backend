<?php

namespace Tests\Feature\Concerns;

use App\Http\Middleware\EnsurePasswordChanged;
use App\Models\User;
use Illuminate\Support\Facades\Http;

trait InteractsWithExpoPush
{
    private const DEVICE_A = 'ExponentPushToken[device-a]';

    private const DEVICE_B = 'ExponentPushToken[device-b]';

    private const PUSH_TOKENS_URL = '/api/mis/mobile/push-tokens';

    private const NOTIFICATIONS_URL = '/api/mis/mobile/notifications';

    private const GATE_BODY = ['message' => EnsurePasswordChanged::CHANGE_REQUIRED_MESSAGE];

    private const MOBILE_TOKEN_NAME = 'test-phone';

    /**
     * @param  list<array<string, mixed>>  $tickets
     */
    private function fakeExpoTickets(array $tickets): void
    {
        Http::fake([config('services.expo.push_url') => Http::response(['data' => $tickets])]);
    }

    /**
     * @param  array<string, array<string, mixed>>  $receipts
     */
    private function fakeExpoReceipts(array $receipts): void
    {
        Http::fake([config('services.expo.receipts_url') => Http::response(['data' => $receipts])]);
    }

    private function createMobileToken(User $user): string
    {
        return $user->createToken(self::MOBILE_TOKEN_NAME)->plainTextToken;
    }
}
