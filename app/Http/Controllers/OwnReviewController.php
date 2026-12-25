<?php

namespace App\Http\Controllers;

use App\Http\Requests\AcknowledgeOwnReviewRequest;
use App\Http\Requests\SelfServiceRequest;
use App\Http\Resources\OwnPerformanceReviewResource;
use App\Http\Resources\PerformanceReviewResource;
use App\Models\PerformanceReview;
use App\Models\ReviewCycle;
use App\Support\PerformanceReviewTransitions;
use Illuminate\Http\JsonResponse;

/** The caller's own reviews, readable once submitted; the employee acknowledges here. */
class OwnReviewController extends Controller
{
    public function listOwnReviews(SelfServiceRequest $request): JsonResponse
    {
        $cycleStartDate = ReviewCycle::select('start_date')->whereColumn('review_cycles.id', 'performance_reviews.review_cycle_id');
        $ownReviews = PerformanceReview::with(PerformanceReview::LIST_RELATIONS)
            ->visibleToReviewee($request->findOwnEmployee())
            ->orderByDesc($cycleStartDate)
            ->orderByDesc('id')
            ->get();

        return response()->json(['performance_reviews' => PerformanceReviewResource::collection($ownReviews)]);
    }

    public function showOwnReview(SelfServiceRequest $request, int $id): JsonResponse
    {
        $review = PerformanceReview::with(PerformanceReview::DETAIL_RELATIONS)->visibleToReviewee($request->findOwnEmployee())->findOrFail($id);

        return response()->json(['performance_review' => OwnPerformanceReviewResource::make($review)]);
    }

    public function acknowledgeOwnReview(AcknowledgeOwnReviewRequest $request, int $id): JsonResponse
    {
        $review = PerformanceReview::visibleToReviewee($request->findOwnEmployee())->findOrFail($id);
        $acknowledgedReview = (new PerformanceReviewTransitions($request->user()))->acknowledgeByEmployee($review, $request->validated('comment'));

        return response()->json(['performance_review' => OwnPerformanceReviewResource::make($acknowledgedReview)]);
    }
}
