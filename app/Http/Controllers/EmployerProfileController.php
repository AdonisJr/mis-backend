<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateEmployerProfileRequest;
use App\Http\Resources\EmployerProfileResource;
use App\Models\EmployerProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class EmployerProfileController extends Controller
{
    public function showProfile(): JsonResponse
    {
        return response()->json(['employer_profile' => new EmployerProfileResource(EmployerProfile::findCurrent()->load('updater'))]);
    }

    public function updateProfile(UpdateEmployerProfileRequest $request): JsonResponse
    {
        DB::transaction(function () use ($request) {
            $profile = EmployerProfile::query()->orderBy('id')->lockForUpdate()->first() ?? new EmployerProfile;
            $profile->fill($request->buildProfileAttributes());
            $profile->forceFill(['updated_by' => $request->user()->id])->save();
        }, EmployerProfile::TRANSACTION_ATTEMPTS);

        return $this->showProfile();
    }
}
