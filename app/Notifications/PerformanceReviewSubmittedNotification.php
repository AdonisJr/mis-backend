<?php

namespace App\Notifications;

use App\Models\PerformanceReview;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

class PerformanceReviewSubmittedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const KIND = 'performance_review';

    public const TITLE = 'Review submitted';

    public const BODY_FORMAT = 'Your performance review for %s was submitted. Open it to acknowledge.';

    public function __construct(public readonly PerformanceReview $review) {}

    // after commit and never fatal: a failed send is reported but cannot undo the submit
    public static function notifyReviewee(PerformanceReview $review): void
    {
        $revieweeUser = $review->employee->user;

        if ($revieweeUser === null) {
            return;
        }

        DB::afterCommit(fn () => rescue(fn () => $revieweeUser->notify(new self($review)), report: true));
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => self::KIND,
            'subject_id' => $this->review->id,
            'status' => PerformanceReview::STATUS_SUBMITTED,
            'title' => self::TITLE,
            'body' => sprintf(self::BODY_FORMAT, $this->review->cycle->name),
        ];
    }
}
