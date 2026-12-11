<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateContributionTimingsRequest;
use App\Http\Resources\ContributionTimingResource;
use App\Models\ContributionTiming;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class ContributionTimingController extends Controller
{
    private const TRANSACTION_ATTEMPTS = 3;

    public function listTimings(): JsonResponse
    {
        $timings = ContributionTiming::all()->sortBy(fn (ContributionTiming $timing) => array_search($timing->contribution, ContributionTiming::CONTRIBUTIONS, true))->values();

        return response()->json(['contribution_timings' => ContributionTimingResource::collection($timings)]);
    }

    public function updateTimings(UpdateContributionTimingsRequest $request): JsonResponse
    {
        DB::transaction(function () use ($request) {
            foreach (ContributionTiming::CONTRIBUTIONS as $contribution) {
                ContributionTiming::updateOrCreate(['contribution' => $contribution], ['timing' => $request->validated($contribution)]);
            }
        }, self::TRANSACTION_ATTEMPTS);

        return $this->listTimings();
    }
}
