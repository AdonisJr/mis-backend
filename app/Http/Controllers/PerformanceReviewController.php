<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\AssignPerformanceReviewerRequest;
use App\Http\Requests\ChangePerformanceReviewStatusRequest;
use App\Http\Requests\ListPerformanceReviewsRequest;
use App\Http\Requests\ReplacePerformanceReviewGoalsRequest;
use App\Http\Requests\SavePerformanceReviewScoresRequest;
use App\Http\Resources\PerformanceReviewDetailResource;
use App\Http\Resources\PerformanceReviewResource;
use App\Models\Employee;
use App\Models\PerformanceReview;
use App\Models\ReviewCycle;
use App\Support\PerformanceReviewEditor;
use App\Support\PerformanceReviewTransitions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class PerformanceReviewController extends Controller
{
    use SearchesPaginatedLists;

    public function listReviews(ListPerformanceReviewsRequest $request): JsonResponse
    {
        $reviewPage = PerformanceReview::with(PerformanceReview::LIST_RELATIONS)
            ->when($request->validated('review_cycle_id'), fn (Builder $query, $cycleId) => $query->where('review_cycle_id', $cycleId))
            ->when($request->validated('employee_id'), fn (Builder $query, $employeeId) => $query->where('employee_id', $employeeId))
            ->when($request->validated('status'), fn (Builder $query, $status) => $query->where('status', $status))
            ->when($request->validated('department_id'), fn (Builder $query, $departmentId) => $query->whereHas('employee', fn (Builder $employeeQuery) => $employeeQuery->where('department_id', $departmentId)))
            ->when($request->has('needs_reviewer') && $request->validated('needs_reviewer') !== null, fn (Builder $query) => $this->filterByReviewer($query, $request->boolean('needs_reviewer')))
            ->orderBy('id')
            ->paginate();

        return response()->json([
            'performance_reviews' => PerformanceReviewResource::collection($reviewPage->getCollection()),
            'meta' => $this->buildPageMeta($reviewPage),
        ]);
    }

    public function showReview(int $id): JsonResponse
    {
        return $this->respondWithReview(PerformanceReview::with(PerformanceReview::DETAIL_RELATIONS)->findOrFail($id));
    }

    public function listEmployeeReviews(int $id): JsonResponse
    {
        $employee = Employee::findOrFail($id);
        $cycleStartDate = ReviewCycle::select('start_date')->whereColumn('review_cycles.id', 'performance_reviews.review_cycle_id');
        $employeeReviews = PerformanceReview::with(PerformanceReview::LIST_RELATIONS)
            ->where('employee_id', $employee->id)
            ->orderBy($cycleStartDate)
            ->orderBy('id')
            ->get();

        return response()->json(['performance_reviews' => PerformanceReviewResource::collection($employeeReviews)]);
    }

    public function saveScores(SavePerformanceReviewScoresRequest $request, int $id): JsonResponse
    {
        $review = PerformanceReview::findOrFail($id);

        return $this->respondWithReview((new PerformanceReviewEditor($request->user()))->saveScores($review, $request->validated('scores')));
    }

    public function replaceGoals(ReplacePerformanceReviewGoalsRequest $request, int $id): JsonResponse
    {
        $review = PerformanceReview::findOrFail($id);

        return $this->respondWithReview((new PerformanceReviewEditor($request->user()))->replaceGoals($review, $request->validated('goals')));
    }

    public function submitReview(ChangePerformanceReviewStatusRequest $request, int $id): JsonResponse
    {
        $review = PerformanceReview::findOrFail($id);

        return $this->respondWithReview((new PerformanceReviewTransitions($request->user()))->submit($review, $request->validated('note')));
    }

    public function reopenReview(ChangePerformanceReviewStatusRequest $request, int $id): JsonResponse
    {
        $review = PerformanceReview::findOrFail($id);

        return $this->respondWithReview((new PerformanceReviewTransitions($request->user()))->reopen($review, $request->validated('note')));
    }

    public function acknowledgeReview(ChangePerformanceReviewStatusRequest $request, int $id): JsonResponse
    {
        $review = PerformanceReview::findOrFail($id);

        return $this->respondWithReview((new PerformanceReviewTransitions($request->user()))->acknowledgeOnPaper($review, $request->validated('note')));
    }

    public function assignReviewer(AssignPerformanceReviewerRequest $request, int $id): JsonResponse
    {
        $review = PerformanceReview::findOrFail($id);

        return $this->respondWithReview((new PerformanceReviewTransitions($request->user()))->assignReviewer($review, $request->validated('reviewer_employee_id')));
    }

    protected function getSearchColumns(): array
    {
        return [];
    }

    private function filterByReviewer(Builder $reviewQuery, bool $needsReviewer): Builder
    {
        return $needsReviewer ? $reviewQuery->whereNull('reviewer_employee_id') : $reviewQuery->whereNotNull('reviewer_employee_id');
    }

    private function respondWithReview(PerformanceReview $review): JsonResponse
    {
        return response()->json(['performance_review' => PerformanceReviewDetailResource::make($review)]);
    }
}
