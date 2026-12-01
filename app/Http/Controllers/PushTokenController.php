<?php

namespace App\Http\Controllers;

use App\Http\Requests\DeletePushTokenRequest;
use App\Http\Requests\StorePushTokenRequest;
use App\Http\Resources\PushTokenResource;
use App\Models\PushToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class PushTokenController extends Controller
{
    public function registerPushToken(StorePushTokenRequest $request): JsonResponse
    {
        // one device token belongs to the account signed in last on that device
        $pushToken = PushToken::updateOrCreate(
            ['token' => $request->validated('token')],
            ['user_id' => $request->user()->id, 'device_name' => $request->validated('device_name')],
        );

        return response()->json(
            ['push_token' => PushTokenResource::make($pushToken)],
            $pushToken->wasRecentlyCreated ? HttpResponse::HTTP_CREATED : HttpResponse::HTTP_OK,
        );
    }

    public function unregisterPushToken(DeletePushTokenRequest $request): Response
    {
        $request->user()->pushTokens()->where('token', $request->validated('token'))->delete();

        return response()->noContent();
    }
}
