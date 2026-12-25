<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListBenefitPlansRequest;
use App\Http\Requests\StoreBenefitPlanRequest;
use App\Http\Requests\UpdateBenefitPlanRequest;
use App\Http\Resources\BenefitPlanDetailResource;
use App\Http\Resources\BenefitPlanResource;
use App\Models\BenefitPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class BenefitPlanController extends Controller
{
    public function listPlans(ListBenefitPlansRequest $request): JsonResponse
    {
        $plans = BenefitPlan::with(BenefitPlan::DETAIL_RELATIONS)
            ->withCount(BenefitPlan::listEnrollmentCounts())
            ->when($request->filled('is_active'), fn ($query) => $query->where('is_active', (bool) $request->validated('is_active')))
            ->when($request->filled('type'), fn ($query) => $query->where('type', $request->validated('type')))
            ->orderBy('provider')
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        return response()->json(['benefit_plans' => BenefitPlanResource::collection($plans)]);
    }

    public function showPlan(int $id): JsonResponse
    {
        return $this->buildPlanResponse(BenefitPlan::findOrFail($id));
    }

    public function createPlan(StoreBenefitPlanRequest $request): JsonResponse
    {
        $plan = DB::transaction(fn () => $this->createWithinLock($request), BenefitPlan::TRANSACTION_ATTEMPTS);

        return $this->buildPlanResponse($plan)->setStatusCode(Response::HTTP_CREATED);
    }

    public function updatePlan(UpdateBenefitPlanRequest $request, int $id): JsonResponse
    {
        BenefitPlan::findOrFail($id);
        $plan = DB::transaction(fn () => $this->updateWithinLock($request, $id), BenefitPlan::TRANSACTION_ATTEMPTS);

        return $this->buildPlanResponse($plan);
    }

    public function deletePlan(int $id): Response|JsonResponse
    {
        BenefitPlan::findOrFail($id);

        return DB::transaction(fn () => $this->deleteWithinLock($id), BenefitPlan::TRANSACTION_ATTEMPTS);
    }

    public function deactivatePlan(int $id): JsonResponse
    {
        BenefitPlan::findOrFail($id);
        $plan = DB::transaction(fn () => $this->deactivateWithinLock($id), BenefitPlan::TRANSACTION_ATTEMPTS);

        return $plan === null ? $this->buildRefusal(BenefitPlan::ACTIVE_ENROLLMENTS_MESSAGE) : $this->buildPlanResponse($plan);
    }

    public function reactivatePlan(int $id): JsonResponse
    {
        $plan = BenefitPlan::findOrFail($id);
        $plan->forceFill(['is_active' => true])->save();

        return $this->buildPlanResponse($plan);
    }

    private function createWithinLock(StoreBenefitPlanRequest $request): BenefitPlan
    {
        $this->rejectTakenName($request, null);
        $plan = BenefitPlan::create($request->buildPlanAttributes());
        $plan->rates()->create($request->validated('rate'));

        return $plan;
    }

    private function updateWithinLock(UpdateBenefitPlanRequest $request, int $id): BenefitPlan
    {
        $plan = BenefitPlan::lockForUpdate()->findOrFail($id);
        $this->rejectTakenName($request, $id);
        $plan->update($request->buildPlanAttributes());

        return $plan;
    }

    private function deleteWithinLock(int $id): Response|JsonResponse
    {
        // locked so an enrollment cannot slip in between the used check and the delete
        $plan = BenefitPlan::lockForUpdate()->findOrFail($id);

        if ($plan->enrollments()->exists()) {
            return $this->buildRefusal(BenefitPlan::USED_DELETE_MESSAGE);
        }

        $plan->delete();

        return response()->noContent();
    }

    private function deactivateWithinLock(int $id): ?BenefitPlan
    {
        $plan = BenefitPlan::lockForUpdate()->findOrFail($id);

        if ($plan->enrollments()->notEndedBefore(today()->toDateString())->exists()) {
            return null;
        }

        $plan->forceFill(['is_active' => false])->save();

        return $plan;
    }

    private function rejectTakenName(UpdateBenefitPlanRequest $request, ?int $ownId): void
    {
        $isNameTaken = BenefitPlan::withSameProvider($request->validated('provider'))
            ->withSameName($request->validated('name'))
            ->when($ownId !== null, fn ($query) => $query->whereKeyNot($ownId))
            ->lockForUpdate()
            ->exists();

        if ($isNameTaken) {
            throw ValidationException::withMessages(['name' => BenefitPlan::NAME_TAKEN_MESSAGE]);
        }
    }

    private function buildPlanResponse(BenefitPlan $plan): JsonResponse
    {
        $plan->load(BenefitPlan::DETAIL_RELATIONS)->loadCount(BenefitPlan::listEnrollmentCounts());

        return response()->json(['benefit_plan' => BenefitPlanDetailResource::make($plan)]);
    }

    private function buildRefusal(string $message): JsonResponse
    {
        return response()->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
