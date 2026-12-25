<?php

namespace App\Support;

use App\Models\ClassroomObservation;
use App\Models\Employee;
use App\Models\PerformanceReview;
use App\Models\PerformanceReviewEvent;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Content writes of a review (scores, goals, observations); every write locks the review and re-checks its state. */
class PerformanceReviewEditor
{
    public function __construct(private readonly User $actor) {}

    /** @param list<array{criterion_id: int, score: int, comment?: string|null}> $scoreRows */
    public function saveScores(PerformanceReview $review, array $scoreRows): PerformanceReview
    {
        return $this->runLocked($review->id, function (PerformanceReview $lockedReview) use ($scoreRows) {
            $this->saveScoreRows($lockedReview, $scoreRows);
            $this->refreshOverallScore($lockedReview);
        });
    }

    /** @param list<string> $goalTexts */
    public function replaceGoals(PerformanceReview $review, array $goalTexts): PerformanceReview
    {
        return $this->runLocked($review->id, function (PerformanceReview $lockedReview) use ($goalTexts) {
            $lockedReview->goals()->delete();

            foreach (array_values($goalTexts) as $position => $goalText) {
                $lockedReview->goals()->create(['body' => $goalText, 'sort_order' => $position + 1]);
            }
        });
    }

    /** @param array<string, mixed> $observationAttributes */
    public function createObservation(PerformanceReview $review, array $observationAttributes): PerformanceReview
    {
        return $this->runLocked($review->id, function (PerformanceReview $lockedReview) use ($observationAttributes) {
            $this->requireObservations($lockedReview);
            $observation = $lockedReview->observations()->make($observationAttributes);
            $observation->forceFill(['recorded_by_user_id' => $this->actor->id])->save();
        });
    }

    /** @param array<string, mixed> $observationAttributes */
    public function updateObservation(ClassroomObservation $observation, array $observationAttributes): PerformanceReview
    {
        return $this->runLocked($observation->performance_review_id, function (PerformanceReview $lockedReview) use ($observation, $observationAttributes) {
            $this->requireObservations($lockedReview);
            $lockedReview->observations()->findOrFail($observation->id)->update($observationAttributes);
        });
    }

    public function deleteObservation(ClassroomObservation $observation): PerformanceReview
    {
        return $this->runLocked($observation->performance_review_id, function (PerformanceReview $lockedReview) use ($observation) {
            $lockedReview->observations()->findOrFail($observation->id)->delete();
        });
    }

    private function runLocked(int $reviewId, Closure $change): PerformanceReview
    {
        DB::transaction(function () use ($reviewId, $change) {
            $lockedReview = $this->lockEditableReview($reviewId);
            $this->startIfNotStarted($lockedReview);
            $change($lockedReview);
        }, Employee::TRANSACTION_ATTEMPTS);

        return PerformanceReview::with(PerformanceReview::DETAIL_RELATIONS)->findOrFail($reviewId);
    }

    private function lockEditableReview(int $reviewId): PerformanceReview
    {
        $lockedReview = PerformanceReview::with(['cycle', 'template'])->lockForUpdate()->findOrFail($reviewId);

        if (! $lockedReview->isEditable()) {
            throw ValidationException::withMessages(['performance_review' => PerformanceReview::LOCKED_MESSAGE]);
        }

        if (! $lockedReview->cycle->isOpen()) {
            throw ValidationException::withMessages(['performance_review' => PerformanceReview::CYCLE_CLOSED_MESSAGE]);
        }

        return $lockedReview;
    }

    private function startIfNotStarted(PerformanceReview $lockedReview): void
    {
        if ($lockedReview->status !== PerformanceReview::STATUS_NOT_STARTED) {
            return;
        }

        $lockedReview->forceFill(['status' => PerformanceReview::STATUS_IN_REVIEW])->save();
        $lockedReview->recordEvent(new PerformanceReviewEvent([
            'user_id' => $this->actor->id,
            'action' => PerformanceReview::EVENT_START,
            'from_status' => PerformanceReview::STATUS_NOT_STARTED,
            'to_status' => PerformanceReview::STATUS_IN_REVIEW,
        ]));
    }

    private function requireObservations(PerformanceReview $lockedReview): void
    {
        if (! $lockedReview->template->has_observations) {
            throw ValidationException::withMessages(['performance_review' => PerformanceReview::NO_OBSERVATIONS_MESSAGE]);
        }
    }

    /** @param list<array{criterion_id: int, score: int, comment?: string|null}> $scoreRows */
    private function saveScoreRows(PerformanceReview $lockedReview, array $scoreRows): void
    {
        $criterionIds = $lockedReview->template->criteria()->pluck('review_template_criteria.id')->all();

        foreach ($scoreRows as $scoreRow) {
            if (! in_array($scoreRow['criterion_id'], $criterionIds, true)) {
                throw ValidationException::withMessages(['scores' => PerformanceReview::UNKNOWN_CRITERION_MESSAGE]);
            }

            $lockedReview->scores()->updateOrCreate(
                ['review_template_criterion_id' => $scoreRow['criterion_id']],
                ['score' => $scoreRow['score'], 'comment' => $scoreRow['comment'] ?? null],
            );
        }
    }

    // null until every criterion of the template has a score
    private function refreshOverallScore(PerformanceReview $lockedReview): void
    {
        $criteria = $lockedReview->template->criteria()->get();
        $scoresByCriterion = $lockedReview->scores()->get()->keyBy('review_template_criterion_id');
        $weightedScores = [];

        foreach ($criteria as $criterion) {
            $weightedScores[] = ['weight' => (string) $criterion->weight, 'score' => $scoresByCriterion->get($criterion->id)?->score];
        }

        $isComplete = $criteria->isNotEmpty() && ! in_array(null, array_column($weightedScores, 'score'), true);
        $calculator = new PerformanceScoreCalculator($lockedReview->template->scale_labels);
        $overallScore = $isComplete ? $calculator->computeOverallScore($weightedScores) : null;

        $lockedReview->forceFill([
            'overall_score' => $overallScore,
            'rating_label' => $overallScore === null ? null : $calculator->findRatingLabel($overallScore),
        ])->save();
    }
}
