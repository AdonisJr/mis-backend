<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListReviewCyclesRequest;
use App\Http\Requests\SaveReviewCycleRequest;
use App\Http\Resources\ReviewCycleResource;
use App\Models\Employee;
use App\Models\PerformanceReview;
use App\Models\ReviewCycle;
use App\Support\ReviewCycleOpener;
use App\Support\ReviewCycleProgressBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ReviewCycleController extends Controller
{
    use SearchesPaginatedLists;

    private const CYCLE_FIELDS = ['name', 'school_year_id', 'period', 'start_date', 'due_date'];

    public function listCycles(ListReviewCyclesRequest $request): JsonResponse
    {
        $cyclePage = $this->buildCycleQuery()
            ->when($request->validated('school_year_id'), fn (Builder $query, $schoolYearId) => $query->where('school_year_id', $schoolYearId))
            ->when($request->validated('status'), fn (Builder $query, $status) => $query->where('status', $status))
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->paginate();

        return response()->json([
            'review_cycles' => ReviewCycleResource::collection($cyclePage->getCollection()),
            'meta' => $this->buildPageMeta($cyclePage),
        ]);
    }

    public function showCycle(int $id): JsonResponse
    {
        $cycle = $this->buildCycleQuery()->findOrFail($id);

        return response()->json([
            'review_cycle' => ReviewCycleResource::make($cycle),
            'progress' => (new ReviewCycleProgressBuilder($cycle))->build(),
        ]);
    }

    public function createCycle(SaveReviewCycleRequest $request): JsonResponse
    {
        $cycleId = DB::transaction(function () use ($request) {
            $cycle = ReviewCycle::create($request->safe()->only(self::CYCLE_FIELDS));
            $cycle->assignments()->createMany($this->buildAssignmentAttributes($request));

            return $cycle->id;
        }, Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['review_cycle' => ReviewCycleResource::make($this->buildCycleQuery()->findOrFail($cycleId))], Response::HTTP_CREATED);
    }

    public function updateCycle(SaveReviewCycleRequest $request, int $id): JsonResponse
    {
        ReviewCycle::findOrFail($id);
        DB::transaction(function () use ($request, $id) {
            $lockedCycle = $this->lockDraftCycle($id);
            $lockedCycle->fill($request->safe()->only(self::CYCLE_FIELDS))->save();
            $lockedCycle->assignments()->delete();
            $lockedCycle->assignments()->createMany($this->buildAssignmentAttributes($request));
        }, Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['review_cycle' => ReviewCycleResource::make($this->buildCycleQuery()->findOrFail($id))]);
    }

    public function deleteCycle(int $id): Response
    {
        ReviewCycle::findOrFail($id);
        DB::transaction(fn () => $this->lockDraftCycle($id)->delete(), Employee::TRANSACTION_ATTEMPTS);

        return response()->noContent();
    }

    public function openCycle(int $id): JsonResponse
    {
        ReviewCycle::findOrFail($id);
        [, $generatedCount] = (new ReviewCycleOpener($id))->open();

        return response()->json([
            'review_cycle' => ReviewCycleResource::make($this->buildCycleQuery()->findOrFail($id)),
            'generated_count' => $generatedCount,
        ]);
    }

    public function closeCycle(int $id): JsonResponse
    {
        ReviewCycle::findOrFail($id);
        DB::transaction(function () use ($id) {
            $lockedCycle = ReviewCycle::lockForUpdate()->findOrFail($id);

            if (! $lockedCycle->isOpen()) {
                throw ValidationException::withMessages(['review_cycle' => ReviewCycle::NOT_OPEN_MESSAGE]);
            }

            $lockedCycle->forceFill(['status' => ReviewCycle::STATUS_CLOSED, 'closed_at' => now()])->save();
        }, Employee::TRANSACTION_ATTEMPTS);

        return response()->json(['review_cycle' => ReviewCycleResource::make($this->buildCycleQuery()->findOrFail($id))]);
    }

    protected function getSearchColumns(): array
    {
        return [];
    }

    /** @return Builder<ReviewCycle> */
    private function buildCycleQuery(): Builder
    {
        return ReviewCycle::with(['schoolYear', 'assignments.template', 'assignments.position'])
            ->withCount([
                'reviews',
                'reviews as submitted_reviews_count' => fn (Builder $reviewQuery) => $reviewQuery->whereIn('status', PerformanceReview::REVIEWEE_VISIBLE_STATUSES),
            ]);
    }

    private function lockDraftCycle(int $id): ReviewCycle
    {
        $lockedCycle = ReviewCycle::lockForUpdate()->findOrFail($id);

        if (! $lockedCycle->isDraft()) {
            throw ValidationException::withMessages(['review_cycle' => ReviewCycle::NOT_DRAFT_MESSAGE]);
        }

        return $lockedCycle;
    }

    /** @return list<array{review_template_id: int, position_id: int, employment_type: string|null}> */
    private function buildAssignmentAttributes(SaveReviewCycleRequest $request): array
    {
        return collect($request->validated('assignments'))
            ->map(fn (array $assignment) => [
                'review_template_id' => $assignment['review_template_id'],
                'position_id' => $assignment['position_id'],
                'employment_type' => $assignment['employment_type'] ?? null,
            ])
            ->values()
            ->all();
    }
}
