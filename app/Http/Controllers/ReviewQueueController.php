<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListReviewQueueRequest;
use App\Http\Requests\ReplaceQueuedReviewGoalsRequest;
use App\Http\Requests\SaveQueuedReviewScoresRequest;
use App\Http\Requests\SelfServiceRequest;
use App\Http\Resources\PerformanceReviewDetailResource;
use App\Http\Resources\PerformanceReviewResource;
use App\Models\PerformanceReview;
use App\Support\PerformanceReviewEditor;
use App\Support\PerformanceReviewTransitions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/** The reviews the caller is assigned to review, or heads the department of; reviewing reuses the HR support classes. */
class ReviewQueueController extends Controller
{
    use SearchesPaginatedLists;

    public function listQueue(ListReviewQueueRequest $request): JsonResponse
    {
        $queuePage = PerformanceReview::with(PerformanceReview::LIST_RELATIONS)
            ->reviewableBy($request->findOwnEmployee())
            ->when($request->validated('review_cycle_id'), fn (Builder $query, $cycleId) => $query->where('review_cycle_id', $cycleId))
            ->when($request->validated('status'), fn (Builder $query, $status) => $query->where('status', $status))
            ->orderBy('id')
            ->paginate();

        return response()->json([
            'performance_reviews' => PerformanceReviewResource::collection($queuePage->getCollection()),
            'meta' => $this->buildPageMeta($queuePage),
        ]);
    }

    public function showQueuedReview(SelfServiceRequest $request, int $id): JsonResponse
    {
        $review = PerformanceReview::with(PerformanceReview::DETAIL_RELATIONS)->reviewableBy($request->findOwnEmployee())->findOrFail($id);

        return $this->respondWithReview($review);
    }

    public function saveQueuedScores(SaveQueuedReviewScoresRequest $request, int $id): JsonResponse
    {
        $review = PerformanceReview::reviewableBy($request->findOwnEmployee())->findOrFail($id);

        return $this->respondWithReview((new PerformanceReviewEditor($request->user()))->saveScores($review, $request->validated('scores')));
    }

    public function replaceQueuedGoals(ReplaceQueuedReviewGoalsRequest $request, int $id): JsonResponse
    {
        $review = PerformanceReview::reviewableBy($request->findOwnEmployee())->findOrFail($id);

        return $this->respondWithReview((new PerformanceReviewEditor($request->user()))->replaceGoals($review, $request->validated('goals')));
    }

    public function submitQueuedReview(SelfServiceRequest $request, int $id): JsonResponse
    {
        $review = PerformanceReview::reviewableBy($request->findOwnEmployee())->findOrFail($id);

        return $this->respondWithReview((new PerformanceReviewTransitions($request->user()))->submit($review, null));
    }

    protected function getSearchColumns(): array
    {
        return [];
    }

    private function respondWithReview(PerformanceReview $review): JsonResponse
    {
        return response()->json(['performance_review' => PerformanceReviewDetailResource::make($review)]);
    }
}
