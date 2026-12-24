<?php

namespace App\Http\Controllers;

use App\Http\Requests\DecideLeaveRequestRequest;
use App\Http\Requests\SelfServiceRequest;
use App\Http\Requests\StoreLeaveRequestRequest;
use App\Http\Resources\LeaveRequestDetailResource;
use App\Http\Resources\OwnLeaveRequestDetailResource;
use App\Models\Employee;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestEvent;
use App\Notifications\RequestDecidedNotification;
use App\Support\LeaveBalanceCheck;
use App\Support\LeaveBalanceLedger;
use App\Support\LeaveDayCounter;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class LeaveRequestDecisionController extends Controller
{
    public const INSUFFICIENT_MESSAGE = 'The %d leave balance is no longer enough to approve this request.';

    public const NOT_CANCELLABLE_MESSAGE = 'Only a pending or approved request can be cancelled.';

    public const STARTED_MESSAGE = 'An approved request can only be cancelled before its start date.';

    public const OWN_CANCEL_MESSAGE = 'Only a pending request can be cancelled here. Ask HR to cancel an approved leave.';

    private const DETAIL_RELATIONS = ['employee.department.head', 'leaveType', 'requestedBy', 'decidedBy', 'cancelledBy', 'events.user'];

    private const ACTION_BY_STATUS = [
        LeaveRequest::STATUS_APPROVED => LeaveRequestEvent::ACTION_APPROVE,
        LeaveRequest::STATUS_REJECTED => LeaveRequestEvent::ACTION_REJECT,
        LeaveRequest::STATUS_CANCELLED => LeaveRequestEvent::ACTION_CANCEL,
    ];

    public function approveRequest(DecideLeaveRequestRequest $request, int $id): JsonResponse
    {
        $employeeId = LeaveRequest::findOrFail($id)->employee_id;
        $outcome = DB::transaction(fn () => $this->approveWithinLock($id, $employeeId), LeaveRequest::TRANSACTION_ATTEMPTS);
        $outcome instanceof LeaveRequest && RequestDecidedNotification::notifySubject($outcome);

        return $this->finish($outcome);
    }

    public function rejectRequest(DecideLeaveRequestRequest $request, int $id): JsonResponse
    {
        $employeeId = LeaveRequest::findOrFail($id)->employee_id;
        $outcome = DB::transaction(fn () => $this->rejectWithinLock($id, $employeeId), LeaveRequest::TRANSACTION_ATTEMPTS);
        $outcome instanceof LeaveRequest && RequestDecidedNotification::notifySubject($outcome);

        return $this->finish($outcome);
    }

    public function cancelRequest(int $id): JsonResponse
    {
        $employeeId = LeaveRequest::findOrFail($id)->employee_id;

        return $this->finish(DB::transaction(fn () => $this->cancelWithinLock($id, $employeeId), LeaveRequest::TRANSACTION_ATTEMPTS));
    }

    public function cancelOwnRequest(SelfServiceRequest $request, int $id): JsonResponse
    {
        // another employee's row answers 404, never 403
        $employeeId = LeaveRequest::where('employee_id', $request->findOwnEmployee()->id)->findOrFail($id)->employee_id;
        $outcome = DB::transaction(fn () => $this->cancelPendingWithinLock($id, $employeeId), LeaveRequest::TRANSACTION_ATTEMPTS);

        return $this->finish($outcome, OwnLeaveRequestDetailResource::class);
    }

    // lock order: employee, then the request, then the balances by year ascending
    private function approveWithinLock(int $id, int $employeeId): LeaveRequest|JsonResponse
    {
        $leaveRequest = $this->lockRequest($id, $employeeId);

        if (! $leaveRequest->isPending()) {
            return $this->buildRefusal(TimeCorrectionController::NOT_PENDING_MESSAGE);
        }

        $refusalMessage = $this->recountDays($leaveRequest) ?? $this->findLockedMessage($leaveRequest) ?? $this->debitBalances($leaveRequest);

        if ($refusalMessage !== null) {
            return $this->buildRefusal($refusalMessage);
        }

        $leaveRequest->forceFill(['status' => LeaveRequest::STATUS_APPROVED, 'decided_by_user_id' => auth()->id(), 'decided_at' => now()]);
        $this->saveTransition($leaveRequest, ['days' => $leaveRequest->days, 'days_by_year' => $leaveRequest->days_by_year]);

        return $leaveRequest;
    }

    private function rejectWithinLock(int $id, int $employeeId): LeaveRequest|JsonResponse
    {
        $leaveRequest = $this->lockRequest($id, $employeeId);

        if (! $leaveRequest->isPending()) {
            return $this->buildRefusal(TimeCorrectionController::NOT_PENDING_MESSAGE);
        }

        $leaveRequest->forceFill(['status' => LeaveRequest::STATUS_REJECTED, 'decided_by_user_id' => auth()->id(), 'decided_at' => now()]);
        $this->saveTransition($leaveRequest, []);

        return $leaveRequest;
    }

    private function cancelWithinLock(int $id, int $employeeId): LeaveRequest|JsonResponse
    {
        $leaveRequest = $this->lockRequest($id, $employeeId);
        $refusalMessage = $this->findNotCancellableMessage($leaveRequest);

        if ($refusalMessage !== null) {
            return $this->buildRefusal($refusalMessage);
        }

        return $this->saveCancellation($leaveRequest);
    }

    private function cancelPendingWithinLock(int $id, int $employeeId): LeaveRequest|JsonResponse
    {
        $leaveRequest = $this->lockRequest($id, $employeeId);

        if (! $leaveRequest->isPending()) {
            return $this->buildRefusal(self::OWN_CANCEL_MESSAGE);
        }

        return $this->saveCancellation($leaveRequest);
    }

    private function saveCancellation(LeaveRequest $leaveRequest): LeaveRequest
    {
        $creditedDays = $this->creditDebits($leaveRequest);
        $leaveRequest->forceFill(['status' => LeaveRequest::STATUS_CANCELLED, 'cancelled_by_user_id' => auth()->id(), 'cancelled_at' => now()]);
        $this->saveTransition($leaveRequest, ['credited' => $creditedDays]);

        return $leaveRequest;
    }

    // the employee id was read before the transaction, so this lock is its first statement and an approval waiting on the employee still sees the current state
    private function lockRequest(int $id, int $employeeId): LeaveRequest
    {
        $employee = Employee::lockForUpdate()->findOrFail($employeeId);
        $leaveRequest = LeaveRequest::with('leaveType')->lockForUpdate()->findOrFail($id);

        return $leaveRequest->setRelation('employee', $employee);
    }

    // the working dates may have changed since filing (holiday, schedule), so the days are counted again; returns a refusal message
    private function recountDays(LeaveRequest $leaveRequest): ?string
    {
        $workingDates = (new LeaveDayCounter($leaveRequest->employee))->listWorkingDates($leaveRequest->start_date->toImmutable(), $leaveRequest->end_date->toImmutable());

        if ($workingDates === []) {
            return StoreLeaveRequestRequest::ZERO_DAYS_MESSAGE;
        }

        $daysByYear = LeaveDayCounter::buildDaysByYear($workingDates, $leaveRequest->half_day_portion);
        $leaveRequest->forceFill(['days' => LeaveDayCounter::sumDays($daysByYear), 'days_by_year' => $daysByYear]);
        $maxDays = $leaveRequest->leaveType->max_days_per_request;

        if ($maxDays !== null && BigDecimal::of($leaveRequest->days)->isGreaterThan($maxDays)) {
            return sprintf(StoreLeaveRequestRequest::MAX_DAYS_MESSAGE, $maxDays);
        }

        return null;
    }

    private function findLockedMessage(LeaveRequest $leaveRequest): ?string
    {
        $isLocked = $leaveRequest->employee->isTimekeepingLockedBetween($leaveRequest->start_date->toImmutable(), $leaveRequest->end_date->toImmutable());

        return $isLocked ? Employee::TIMEKEEPING_LOCKED_MESSAGE : null;
    }

    // every year is checked on the locked rows before the first debit, so a short year leaves all balances unchanged
    private function debitBalances(LeaveRequest $leaveRequest): ?string
    {
        if (! $leaveRequest->leaveType->isBalanceBased()) {
            return null;
        }

        $ledger = new LeaveBalanceLedger($leaveRequest->employee, $leaveRequest->leaveType);
        $lockedBalances = [];

        foreach ($leaveRequest->days_by_year as $year => $days) {
            $lockedBalances[(int) $year] = $ledger->lockBalance((int) $year);
        }

        $uncoveredYear = (new LeaveBalanceCheck($leaveRequest))->findUncoveredYear($lockedBalances);

        if ($uncoveredYear !== null) {
            return sprintf(self::INSUFFICIENT_MESSAGE, $uncoveredYear);
        }

        foreach ($leaveRequest->days_by_year as $year => $days) {
            $ledger->postEntry($lockedBalances[(int) $year], $this->buildEntry(LeaveBalanceEntry::TYPE_REQUEST_DEBIT, BigDecimal::of($days)->negated(), $leaveRequest));
        }

        return null;
    }

    private function findNotCancellableMessage(LeaveRequest $leaveRequest): ?string
    {
        if (! in_array($leaveRequest->status, LeaveRequest::ACTIVE_STATUSES, true)) {
            return self::NOT_CANCELLABLE_MESSAGE;
        }

        if ($leaveRequest->isPending()) {
            return null;
        }

        if (! $leaveRequest->isCancellableOn(CarbonImmutable::today())) {
            return self::STARTED_MESSAGE;
        }

        return $this->findLockedMessage($leaveRequest);
    }

    /** @return array<int, string> the days credited back per year; empty for a request without balance debits */
    private function creditDebits(LeaveRequest $leaveRequest): array
    {
        $debitEntries = $leaveRequest->balanceEntries()
            ->where('entry_type', LeaveBalanceEntry::TYPE_REQUEST_DEBIT)
            ->with('balance')
            ->get()
            ->sortBy(fn (LeaveBalanceEntry $debitEntry) => $debitEntry->balance->year);
        $ledger = new LeaveBalanceLedger($leaveRequest->employee, $leaveRequest->leaveType);
        $creditedDays = [];

        foreach ($debitEntries as $debitEntry) {
            $creditedDays[$debitEntry->balance->year] = (string) BigDecimal::of($debitEntry->amount)->negated()->toScale(2);
            $balance = $ledger->lockBalance($debitEntry->balance->year);
            $ledger->postEntry($balance, $this->buildEntry(LeaveBalanceEntry::TYPE_CANCEL_CREDIT, BigDecimal::of($debitEntry->amount)->negated(), $leaveRequest));
        }

        return $creditedDays;
    }

    private function buildEntry(string $entryType, BigDecimal $signedDays, LeaveRequest $leaveRequest): LeaveBalanceEntry
    {
        return new LeaveBalanceEntry([
            'entry_type' => $entryType,
            'amount' => (string) $signedDays->toScale(2),
            'leave_request_id' => $leaveRequest->id,
            'user_id' => auth()->id(),
        ]);
    }

    // the event is written from the status the request had before this change, so it is recorded before the save
    /** @param array<string, mixed> $payload */
    private function saveTransition(LeaveRequest $leaveRequest, array $payload): void
    {
        $fromStatus = $leaveRequest->getOriginal('status');
        $leaveRequest->save();
        $leaveRequest->events()->create([
            'user_id' => auth()->id(),
            'action' => self::ACTION_BY_STATUS[$leaveRequest->status],
            'from_status' => $fromStatus,
            'to_status' => $leaveRequest->status,
            'payload' => $payload,
        ]);
    }

    /** @param class-string<LeaveRequestDetailResource> $resourceClass */
    private function finish(LeaveRequest|JsonResponse $outcome, string $resourceClass = LeaveRequestDetailResource::class): JsonResponse
    {
        if ($outcome instanceof JsonResponse) {
            return $outcome;
        }

        return response()->json(['leave_request' => $resourceClass::make($outcome->load(self::DETAIL_RELATIONS))]);
    }

    private function buildRefusal(string $message): JsonResponse
    {
        return response()->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
