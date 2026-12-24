<?php

namespace App\Notifications;

use App\Models\PayrollPayslip;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

class PayslipAvailableNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const KIND = 'payslip';

    public const TITLE = 'Payslip available';

    public const BODY_FORMAT = 'Your payslip for pay date %s (%s) is available.';

    public const DATE_FORMAT = 'Y-m-d';

    public function __construct(public readonly PayrollPayslip $payslip) {}

    // after commit and never fatal: a failed send is reported but cannot undo the posting or the render
    public static function notifyEmployee(PayrollPayslip $payslip): void
    {
        $employeeUser = $payslip->line->employee->user;

        if ($employeeUser === null) {
            return;
        }

        DB::afterCommit(fn () => rescue(fn () => $employeeUser->notify(new self($payslip)), report: true));
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $payrollRun = $this->payslip->line->run;

        return [
            'kind' => self::KIND,
            'subject_id' => $this->payslip->id,
            'status' => null,
            'title' => self::TITLE,
            'body' => sprintf(self::BODY_FORMAT, $payrollRun->pay_date->format(self::DATE_FORMAT), $payrollRun->run_number),
        ];
    }
}
