<?php

namespace App\Http\Controllers;

use App\Http\Requests\AdjustLeaveBalanceRequest;
use App\Http\Resources\LeaveBalanceDetailResource;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Support\LeaveBalanceCheck;
use App\Support\LeaveBalanceLedger;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class LeaveBalanceAdjustmentController extends Controller
{
    public function adjustBalance(AdjustLeaveBalanceRequest $request): JsonResponse
    {
        $balance = DB::transaction(fn () => $this->adjustWithinLock($request), LeaveRequest::TRANSACTION_ATTEMPTS);
        $pendingDays = LeaveBalanceCheck::indexPendingDays([$balance->employee_id])[$balance->employee_id][$balance->leave_type_id][$balance->year] ?? '0.00';

        return response()->json(
            ['leave_balance' => LeaveBalanceDetailResource::make($balance)->includePending($pendingDays)],
            Response::HTTP_CREATED,
        );
    }

    // lock order: employee, then the balance row
    private function adjustWithinLock(AdjustLeaveBalanceRequest $request): LeaveBalance
    {
        $employee = Employee::lockForUpdate()->findOrFail($request->validated('employee_id'));
        $ledger = new LeaveBalanceLedger($employee, LeaveType::findOrFail($request->validated('leave_type_id')));
        $balance = $ledger->lockBalance((int) $request->validated('year'));

        if ($balance->findAvailable()->plus($request->validated('amount'))->isLessThan(BigDecimal::zero())) {
            throw ValidationException::withMessages(['amount' => AdjustLeaveBalanceRequest::NEGATIVE_MESSAGE]);
        }

        $ledger->postEntry($balance, new LeaveBalanceEntry([
            'entry_type' => LeaveBalanceEntry::TYPE_ADJUSTMENT,
            'amount' => (string) BigDecimal::of($request->validated('amount'))->toScale(2),
            'reason' => $request->validated('reason'),
            'user_id' => $request->user()->id,
        ]));

        return $balance->load(['employee.department', 'leaveType', 'entries.user']);
    }
}
