<?php

namespace App\Http\Controllers;

use App\Http\Requests\ChangeStaffPasswordRequest;
use App\Http\Requests\LoginUserRequest;
use App\Http\Resources\UserResource;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private const TOKEN_NAME = 'mis';

    public const DEACTIVATED_MESSAGE = 'This account is deactivated.';

    public function login(LoginUserRequest $request): JsonResponse
    {
        $user = User::where('email', $request->validated('email'))->first();

        // same error for unknown email and wrong password so the response does not reveal which accounts exist
        if (! $user || ! Hash::check($request->validated('password'), $user->password) || $user->hasAnyRole(Role::MOBILE_ROLES)) {
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        // checked after the password so the deactivated notice never confirms an account to someone without its credentials
        if (! $user->is_active) {
            throw ValidationException::withMessages(['email' => self::DEACTIVATED_MESSAGE]);
        }

        $plainTextToken = $user->createToken(self::TOKEN_NAME)->plainTextToken;

        return response()->json([
            'token' => $plainTextToken,
            'user' => UserResource::make($user->load('roles')),
        ]);
    }

    public function fetchCurrentUser(Request $request): JsonResponse
    {
        return response()->json([
            'user' => UserResource::make($request->user()->load('roles')),
        ]);
    }

    public function changePassword(ChangeStaffPasswordRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->forceFill(['password' => $request->validated('password'), 'must_change_password' => false])->save();
        // tokens minted with the temporary password must not outlive it; the gate checks only the user flag
        $user->tokens()->whereKeyNot($user->currentAccessToken()->getKey())->delete();

        return response()->json(['user' => UserResource::make($user->load('roles'))]);
    }

    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }
}
