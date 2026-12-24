<?php

namespace App\Notifications;

use App\Models\EmployeeChangeRequest;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\TimeCorrection;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

class RequestDecidedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const KIND_BY_CLASS = [
        LeaveRequest::class => 'leave_request',
        TimeCorrection::class => 'time_correction',
        OvertimeRequest::class => 'overtime_request',
        EmployeeChangeRequest::class => 'change_request',
    ];

    public const LABEL_BY_KIND = [
        'leave_request' => 'leave request',
        'time_correction' => 'time correction',
        'overtime_request' => 'overtime request',
        'change_request' => 'personal data change request',
    ];

    public const TITLE_FORMAT = 'Request %s';

    public const BODY_FORMAT = 'Your %s of %s was %s.';

    public const DATE_FORMAT = 'Y-m-d';

    public function __construct(public readonly LeaveRequest|TimeCorrection|OvertimeRequest|EmployeeChangeRequest $decidedRequest) {}

    // after commit and never fatal: a failed send is reported but cannot undo the decision
    public static function notifySubject(LeaveRequest|TimeCorrection|OvertimeRequest|EmployeeChangeRequest $decidedRequest): void
    {
        $subjectUser = $decidedRequest->employee->user;

        if ($subjectUser === null) {
            return;
        }

        DB::afterCommit(fn () => rescue(fn () => $subjectUser->notify(new self($decidedRequest)), report: true));
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $kind = self::KIND_BY_CLASS[$this->decidedRequest::class];

        return [
            'kind' => $kind,
            'subject_id' => $this->decidedRequest->id,
            'status' => $this->decidedRequest->status,
            'title' => sprintf(self::TITLE_FORMAT, $this->decidedRequest->status),
            'body' => sprintf(self::BODY_FORMAT, self::LABEL_BY_KIND[$kind], $this->findSubjectDate(), $this->decidedRequest->status),
        ];
    }

    private function findSubjectDate(): string
    {
        $subjectDate = match ($this->decidedRequest::class) {
            LeaveRequest::class => $this->decidedRequest->start_date,
            EmployeeChangeRequest::class => $this->decidedRequest->created_at,
            default => $this->decidedRequest->date,
        };

        return $subjectDate->format(self::DATE_FORMAT);
    }
}
