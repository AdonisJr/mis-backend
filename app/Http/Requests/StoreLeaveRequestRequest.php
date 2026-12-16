<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Support\LeaveBalanceCheck;
use App\Support\LeaveDayCounter;
use Brick\Math\BigDecimal;
use Illuminate\Validation\Validator;

class StoreLeaveRequestRequest extends PreviewLeaveDayCountRequest
{
    public const INACTIVE_TYPE_MESSAGE = 'The leave type is inactive.';

    public const CONFIRMATION_MESSAGE = 'Confirm that the employee qualifies for this leave type.';

    public const HALF_DAY_NOT_ALLOWED_MESSAGE = 'This leave type does not allow half days.';

    public const ZERO_DAYS_MESSAGE = 'The dates cover no working days for this employee.';

    public const OVERLAP_MESSAGE = 'The employee already has a pending or approved leave request on these dates.';

    public const MAX_DAYS_MESSAGE = 'This leave type allows at most %s day(s) per request.';

    private ?LeaveType $leaveType = null;

    private ?Employee $employee = null;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'leave_type_id' => StoreSectionRequest::buildIdRules('required', LeaveType::class),
            'reason' => ['required', 'string', 'max:500'],
            'is_confirmed' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            ...parent::after(),
            fn (Validator $validator) => $this->rejectInactiveType($validator),
            fn (Validator $validator) => $this->rejectHalfDayNotAllowed($validator),
            fn (Validator $validator) => $this->rejectMissingConfirmation($validator),
            fn (Validator $validator) => $this->rejectIneligibleEmployee($validator),
            fn (Validator $validator) => $this->rejectZeroDays($validator),
            fn (Validator $validator) => $this->rejectOverLimit($validator),
            fn (Validator $validator) => $this->rejectOverlap($validator),
            fn (Validator $validator) => $this->rejectShortfall($validator),
        ];
    }

    // unsaved: the controller fills the requester and saves it after its locked re-checks
    public function buildDraftRequest(): LeaveRequest
    {
        $leaveType = $this->findLeaveType();
        $workingDates = $this->findWorkingDates();
        $daysByYear = LeaveDayCounter::buildDaysByYear($workingDates, $this->input('half_day_portion'));
        $draftRequest = new LeaveRequest([
            'start_date' => $this->input('start_date'),
            'end_date' => $this->input('end_date'),
            'half_day_portion' => $this->input('half_day_portion'),
            'reason' => $this->input('reason'),
            'is_confirmed' => $this->boolean('is_confirmed'),
        ]);
        $draftRequest->forceFill([
            'employee_id' => (int) $this->input('employee_id'),
            'leave_type_id' => $leaveType->id,
            'days' => LeaveDayCounter::sumDays($daysByYear),
            'days_by_year' => $daysByYear,
            'is_paid' => $leaveType->is_paid,
        ]);
        $draftRequest->setRelation('leaveType', $leaveType);
        $draftRequest->setRelation('employee', $this->findEmployee());

        return $draftRequest;
    }

    public function findOverlapMessage(): ?string
    {
        $hasOverlap = LeaveRequest::where('employee_id', $this->input('employee_id'))
            ->whereIn('status', LeaveRequest::ACTIVE_STATUSES)
            ->whereDate('start_date', '<=', $this->input('end_date'))
            ->whereDate('end_date', '>=', $this->input('start_date'))
            ->exists();

        return $hasOverlap ? self::OVERLAP_MESSAGE : null;
    }

    public function findShortfallMessage(): ?string
    {
        if (! $this->findLeaveType()->isBalanceBased()) {
            return null;
        }

        $balanceCheck = new LeaveBalanceCheck($this->buildDraftRequest());
        $shortYear = $balanceCheck->findShortYear();

        return $shortYear === null ? null : $balanceCheck->buildShortfallMessage($shortYear);
    }

    protected function findEmployee(): Employee
    {
        return $this->employee ??= parent::findEmployee();
    }

    private function findLeaveType(): LeaveType
    {
        return $this->leaveType ??= LeaveType::findOrFail($this->input('leave_type_id'));
    }

    private function rejectInactiveType(Validator $validator): void
    {
        if ($validator->errors()->isEmpty() && ! $this->findLeaveType()->is_active) {
            $validator->errors()->add('leave_type_id', self::INACTIVE_TYPE_MESSAGE);
        }
    }

    private function rejectHalfDayNotAllowed(Validator $validator): void
    {
        if ($validator->errors()->isEmpty() && $this->input('half_day_portion') !== null && ! $this->findLeaveType()->is_half_day_allowed) {
            $validator->errors()->add('half_day_portion', self::HALF_DAY_NOT_ALLOWED_MESSAGE);
        }
    }

    private function rejectMissingConfirmation(Validator $validator): void
    {
        if ($validator->errors()->isEmpty() && $this->findLeaveType()->requires_confirmation && ! $this->boolean('is_confirmed')) {
            $validator->errors()->add('is_confirmed', self::CONFIRMATION_MESSAGE);
        }
    }

    private function rejectIneligibleEmployee(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $ineligibleMessage = $this->findLeaveType()->findIneligibilityMessage($this->findEmployee(), $this->parseDate('start_date'));

        if ($ineligibleMessage !== null) {
            $validator->errors()->add('leave_type_id', $ineligibleMessage);
        }
    }

    private function rejectZeroDays(Validator $validator): void
    {
        if ($validator->errors()->isEmpty() && $this->findWorkingDates() === []) {
            $validator->errors()->add('start_date', self::ZERO_DAYS_MESSAGE);
        }
    }

    private function rejectOverLimit(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $maxDays = $this->findLeaveType()->max_days_per_request;

        if ($maxDays === null) {
            return;
        }

        $totalDays = LeaveDayCounter::sumDays(LeaveDayCounter::buildDaysByYear($this->findWorkingDates(), $this->input('half_day_portion')));

        if (BigDecimal::of($totalDays)->isGreaterThan($maxDays)) {
            $validator->errors()->add('end_date', sprintf(self::MAX_DAYS_MESSAGE, $maxDays));
        }
    }

    private function rejectOverlap(Validator $validator): void
    {
        $overlapMessage = $validator->errors()->isEmpty() ? $this->findOverlapMessage() : null;

        if ($overlapMessage !== null) {
            $validator->errors()->add('start_date', $overlapMessage);
        }
    }

    private function rejectShortfall(Validator $validator): void
    {
        $shortfallMessage = $validator->errors()->isEmpty() ? $this->findShortfallMessage() : null;

        if ($shortfallMessage !== null) {
            $validator->errors()->add('leave_type_id', $shortfallMessage);
        }
    }
}
