<?php

namespace App\Http\Controllers;

use App\Http\Requests\SelfServiceRequest;
use App\Http\Resources\SelfProfileResource;
use Illuminate\Http\JsonResponse;

class SelfProfileController extends Controller
{
    public function showProfile(SelfServiceRequest $request): JsonResponse
    {
        return response()->json(['profile' => SelfProfileResource::make($request->findOwnEmployee()->load(['department', 'position']))]);
    }
}
