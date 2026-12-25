<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreBenefitPlanRateRequest;
use App\Http\Resources\BenefitPlanDetailResource;
use App\Models\BenefitPlan;
use App\Models\BenefitPlanRate;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class BenefitPlanRateController extends Controller
{
    public function createRate(StoreBenefitPlanRateRequest $request, int $id): JsonResponse
    {
        BenefitPlan::findOrFail($id);
        $plan = DB::transaction(fn () => $this->createWithinLock($request, $id), BenefitPlan::TRANSACTION_ATTEMPTS);
        $plan->load(BenefitPlan::DETAIL_RELATIONS)->loadCount(BenefitPlan::listEnrollmentCounts());

        return response()->json(['benefit_plan' => BenefitPlanDetailResource::make($plan)], Response::HTTP_CREATED);
    }

    private function createWithinLock(StoreBenefitPlanRateRequest $request, int $id): BenefitPlan
    {
        $plan = BenefitPlan::lockForUpdate()->findOrFail($id);

        if ($plan->rates()->whereDate('effective_from', $request->validated('effective_from'))->exists()) {
            throw ValidationException::withMessages(['effective_from' => BenefitPlanRate::DUPLICATE_DATE_MESSAGE]);
        }

        $plan->rates()->create($request->validated());

        return $plan;
    }
}
