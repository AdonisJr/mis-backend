<?php

namespace App\Notifications;

use App\Models\AttendanceScan;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class AttendanceScanNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const TITLE = 'Attendance';

    public const DIRECTION_LABELS = [
        AttendanceScan::DIRECTION_IN => 'IN',
        AttendanceScan::DIRECTION_OUT => 'OUT',
    ];

    public const TIME_FORMAT = 'g:i A';

    public const DATE_FORMAT = 'M j, Y';

    public function __construct(public readonly AttendanceScan $scan) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database', ExpoPushChannel::class];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => self::TITLE,
            'body' => $this->buildBody(),
            'student_id' => $this->scan->student_id,
            'date' => $this->scan->date->toDateString(),
            'scan_id' => $this->scan->id,
        ];
    }

    /** @return array<string, mixed> */
    public function toExpoPush(object $notifiable): array
    {
        return [
            'title' => self::TITLE,
            'body' => $this->buildBody(),
            'sound' => 'default',
            'data' => $this->buildTapData(),
        ];
    }

    /** @return array<string, mixed> */
    public function buildTapData(): array
    {
        return [
            'notification_id' => $this->id,
            'student_id' => $this->scan->student_id,
            'date' => $this->scan->date->toDateString(),
            'scan_id' => $this->scan->id,
        ];
    }

    private function buildBody(): string
    {
        return sprintf(
            '%s timed %s at %s on %s',
            $this->scan->student->buildFullName(),
            self::DIRECTION_LABELS[$this->scan->direction],
            $this->scan->scanned_at->format(self::TIME_FORMAT),
            $this->scan->date->format(self::DATE_FORMAT),
        );
    }
}
