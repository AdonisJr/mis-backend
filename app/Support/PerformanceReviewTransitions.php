<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\PerformanceReview;
use App\Models\PerformanceReviewEvent;
use App\Models\User;
use App\Notifications\PerformanceReviewSubmittedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Status changes of a review; every one locks the review and re-checks its state. */
class PerformanceReviewTransitions
{
    public function __construct(private readonly User $actor) {}

    public function submit(PerformanceReview $review, ?string $note): PerformanceReview
    {
        return $this->runLocked($review->id, function (PerformanceReview $lockedReview) use ($note) {
            $this->requireStatus($lockedReview, PerformanceReview::STATUS_IN_REVIEW, PerformanceReview::NOT_IN_REVIEW_MESSAGE);
            $this->requireOpenCycle($lockedReview);

            if ($lockedReview->overall_score === null) {
                throw ValidationException::withMessages(['performance_review' => PerformanceReview::INCOMPLETE_MESSAGE]);
            }

            $lockedReview->forceFill([
                'status' => PerformanceReview::STATUS_SUBMITTED,
                'submitted_at' => now(),
                'submitted_by_user_id' => $this->actor->id,
            ]);
            $this->saveWithEvent($lockedReview, $this->describeEvent($lockedReview, PerformanceReview::EVENT_SUBMIT)->fill(['note' => $note]));
            PerformanceReviewSubmittedNotification::notifyReviewee($lockedReview);
        });
    }

    public function reopen(PerformanceReview $review, ?string $note): PerformanceReview
    {
        return $this->runLocked($review->id, function (PerformanceReview $lockedReview) use ($note) {
            $this->requireStatus($lockedReview, PerformanceReview::STATUS_SUBMITTED, PerformanceReview::NOT_SUBMITTED_MESSAGE);
            $this->requireOpenCycle($lockedReview);
            $lockedReview->forceFill([
                'status' => PerformanceReview::STATUS_IN_REVIEW,
                'submitted_at' => null,
                'submitted_by_user_id' => null,
            ]);
            $this->saveWithEvent($lockedReview, $this->describeEvent($lockedReview, PerformanceReview::EVENT_REOPEN)->fill(['note' => $note]));
        });
    }

    public function acknowledgeOnPaper(PerformanceReview $review, ?string $note): PerformanceReview
    {
        return $this->runLocked($review->id, function (PerformanceReview $lockedReview) use ($note) {
            $this->requireStatus($lockedReview, PerformanceReview::STATUS_SUBMITTED, PerformanceReview::NOT_SUBMITTED_MESSAGE);
            $this->markAcknowledged($lockedReview, PerformanceReview::METHOD_PAPER);
            $this->saveWithEvent($lockedReview, $this->describeEvent($lockedReview, PerformanceReview::EVENT_ACKNOWLEDGE)->fill(['note' => $note]));
        });
    }

    public function acknowledgeByEmployee(PerformanceReview $review, ?string $comment): PerformanceReview
    {
        return $this->runLocked($review->id, function (PerformanceReview $lockedReview) use ($comment) {
            $this->requireStatus($lockedReview, PerformanceReview::STATUS_SUBMITTED, PerformanceReview::NOT_SUBMITTED_MESSAGE);
            $this->markAcknowledged($lockedReview, PerformanceReview::METHOD_EMPLOYEE);
            $lockedReview->forceFill(['employee_comment' => $comment]);
            $this->saveWithEvent($lockedReview, $this->describeEvent($lockedReview, PerformanceReview::EVENT_ACKNOWLEDGE));
        });
    }

    public function assignReviewer(PerformanceReview $review, ?int $reviewerEmployeeId): PerformanceReview
    {
        return $this->runLocked($review->id, function (PerformanceReview $lockedReview) use ($reviewerEmployeeId) {
            if (! $lockedReview->isEditable()) {
                throw ValidationException::withMessages(['performance_review' => PerformanceReview::LOCKED_MESSAGE]);
            }

            $this->requireOpenCycle($lockedReview);

            if ($reviewerEmployeeId === $lockedReview->employee_id) {
                throw ValidationException::withMessages(['reviewer_employee_id' => PerformanceReview::SELF_REVIEWER_MESSAGE]);
            }

            $lockedReview->forceFill(['reviewer_employee_id' => $reviewerEmployeeId]);
            $this->saveWithEvent($lockedReview, $this->describeEvent($lockedReview, PerformanceReview::EVENT_REASSIGN)->fill(['reviewer_employee_id' => $reviewerEmployeeId]));
        });
    }

    private function runLocked(int $reviewId, callable $transition): PerformanceReview
    {
        DB::transaction(function () use ($reviewId, $transition) {
            $transition(PerformanceReview::with(['employee.user', 'cycle'])->lockForUpdate()->findOrFail($reviewId));
        }, Employee::TRANSACTION_ATTEMPTS);

        return PerformanceReview::with(PerformanceReview::DETAIL_RELATIONS)->findOrFail($reviewId);
    }

    private function requireStatus(PerformanceReview $lockedReview, string $status, string $message): void
    {
        if ($lockedReview->status !== $status) {
            throw ValidationException::withMessages(['performance_review' => $message]);
        }
    }

    private function requireOpenCycle(PerformanceReview $lockedReview): void
    {
        if (! $lockedReview->cycle->isOpen()) {
            throw ValidationException::withMessages(['performance_review' => PerformanceReview::CYCLE_CLOSED_MESSAGE]);
        }
    }

    private function markAcknowledged(PerformanceReview $lockedReview, string $method): void
    {
        $lockedReview->forceFill([
            'status' => PerformanceReview::STATUS_ACKNOWLEDGED,
            'acknowledged_at' => now(),
            'acknowledged_by_user_id' => $this->actor->id,
            'acknowledgment_method' => $method,
        ]);
    }

    // reads the from-status before the change is saved, so call it ahead of saveWithEvent
    private function describeEvent(PerformanceReview $lockedReview, string $action): PerformanceReviewEvent
    {
        return new PerformanceReviewEvent([
            'user_id' => $this->actor->id,
            'action' => $action,
            'from_status' => $lockedReview->getOriginal('status'),
            'to_status' => $lockedReview->status,
        ]);
    }

    private function saveWithEvent(PerformanceReview $lockedReview, PerformanceReviewEvent $pendingEvent): void
    {
        $lockedReview->save();
        $lockedReview->recordEvent($pendingEvent);
    }
}
