<?php

namespace App\Http\Controllers;

use App\Http\Requests\DeleteClassroomObservationRequest;
use App\Http\Requests\SelfServiceRequest;
use App\Http\Requests\StoreClassroomObservationRequest;
use App\Http\Requests\StoreQueuedObservationRequest;
use App\Http\Requests\UpdateClassroomObservationRequest;
use App\Http\Resources\PerformanceReviewDetailResource;
use App\Models\ClassroomObservation;
use App\Models\Employee;
use App\Models\PerformanceReview;
use App\Support\PerformanceReviewEditor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class ReviewObservationController extends Controller
{
    public function createObservation(StoreClassroomObservationRequest $request, int $id): JsonResponse
    {
        $review = PerformanceReview::findOrFail($id);

        return $this->respondWithReview((new PerformanceReviewEditor($request->user()))->createObservation($review, $request->validated()), Response::HTTP_CREATED);
    }

    public function updateObservation(UpdateClassroomObservationRequest $request, int $id): JsonResponse
    {
        $observation = ClassroomObservation::findOrFail($id);

        return $this->respondWithReview((new PerformanceReviewEditor($request->user()))->updateObservation($observation, $request->validated()));
    }

    public function deleteObservation(DeleteClassroomObservationRequest $request, int $id): JsonResponse
    {
        $observation = ClassroomObservation::findOrFail($id);

        return $this->respondWithReview((new PerformanceReviewEditor($request->user()))->deleteObservation($observation));
    }

    public function createQueuedObservation(StoreQueuedObservationRequest $request, int $id): JsonResponse
    {
        $review = PerformanceReview::reviewableBy($request->findOwnEmployee())->findOrFail($id);

        return $this->respondWithReview((new PerformanceReviewEditor($request->user()))->createObservation($review, $request->validated()), Response::HTTP_CREATED);
    }

    public function updateQueuedObservation(StoreQueuedObservationRequest $request, int $id): JsonResponse
    {
        $observation = $this->findQueuedObservation($request->findOwnEmployee(), $id);

        return $this->respondWithReview((new PerformanceReviewEditor($request->user()))->updateObservation($observation, $request->validated()));
    }

    public function deleteQueuedObservation(SelfServiceRequest $request, int $id): JsonResponse
    {
        $observation = $this->findQueuedObservation($request->findOwnEmployee(), $id);

        return $this->respondWithReview((new PerformanceReviewEditor($request->user()))->deleteObservation($observation));
    }

    private function findQueuedObservation(Employee $reviewer, int $id): ClassroomObservation
    {
        return ClassroomObservation::whereHas('review', fn (Builder $reviewQuery) => $reviewQuery->reviewableBy($reviewer))->findOrFail($id);
    }

    private function respondWithReview(PerformanceReview $review, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json(['performance_review' => PerformanceReviewDetailResource::make($review)], $status);
    }
}
