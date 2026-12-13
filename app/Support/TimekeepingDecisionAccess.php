<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\Role;
use App\Models\TimeCorrection;
use App\Models\User;

class TimekeepingDecisionAccess
{
    public const SELF_DECISION_MESSAGE = 'You cannot approve or reject a request you entered.';

    public const SUBJECT_DECISION_MESSAGE = 'You cannot approve or reject a request about your own time record.';

    public const NOT_PERMITTED_MESSAGE = 'Only an admin or the head of the employee\'s department can approve or reject this request.';

    public function __construct(private readonly User $user) {}

    public function canDecide(TimeCorrection|OvertimeRequest|LeaveRequest $timekeepingRequest): bool
    {
        if ($this->isRequester($timekeepingRequest) || $this->isSubject($timekeepingRequest->employee)) {
            return false;
        }

        return $this->user->hasRole(Role::ADMIN) || $this->isDepartmentHead($timekeepingRequest->employee);
    }

    // checked in this order: the requester, then the subject of the record, then everyone else
    public function resolveRefusalMessage(TimeCorrection|OvertimeRequest|LeaveRequest $timekeepingRequest): string
    {
        if ($this->isRequester($timekeepingRequest)) {
            return self::SELF_DECISION_MESSAGE;
        }

        return $this->isSubject($timekeepingRequest->employee) ? self::SUBJECT_DECISION_MESSAGE : self::NOT_PERMITTED_MESSAGE;
    }

    private function isRequester(TimeCorrection|OvertimeRequest|LeaveRequest $timekeepingRequest): bool
    {
        return (int) $timekeepingRequest->requested_by_user_id === $this->user->id;
    }

    private function isSubject(Employee $employee): bool
    {
        return $employee->user_id !== null && (int) $employee->user_id === $this->user->id;
    }

    private function isDepartmentHead(Employee $employee): bool
    {
        $departmentHead = $employee->department?->head;

        return $departmentHead !== null
            && ! $departmentHead->isSeparated()
            && $departmentHead->user_id !== null
            && (int) $departmentHead->user_id === $this->user->id;
    }
}
