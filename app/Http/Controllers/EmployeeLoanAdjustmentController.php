<?php

namespace App\Http\Controllers;

use App\Http\Requests\AdjustEmployeeLoanRequest;
use App\Http\Resources\EmployeeLoanDetailResource;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanPayment;
use App\Models\PaySchedule;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class EmployeeLoanAdjustmentController extends Controller
{
    public const NOT_ACTIVE_MESSAGE = 'Only an active loan can be adjusted.';

    public function adjustLoan(AdjustEmployeeLoanRequest $request, int $id): JsonResponse
    {
        EmployeeLoan::findOrFail($id);

        return DB::transaction(fn () => $this->adjustWithinLock($request, $id), PaySchedule::TRANSACTION_ATTEMPTS);
    }

    private function adjustWithinLock(AdjustEmployeeLoanRequest $request, int $id): JsonResponse
    {
        $loan = EmployeeLoan::lockForUpdate()->findOrFail($id);

        if (! $loan->isActive()) {
            return response()->json(['message' => self::NOT_ACTIVE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->assertAmountAvailable($request, $loan);

        $loan->recordPayment(new EmployeeLoanPayment([
            'amount' => $request->validated('amount'),
            'source' => EmployeeLoanPayment::SOURCE_MANUAL_ADJUSTMENT,
            'reason' => $request->validated('reason'),
            'paid_on' => $request->resolvePaidOn(),
            'recorded_by_user_id' => $request->user()->id,
        ]));

        return response()->json(['loan' => EmployeeLoanDetailResource::make($loan->load(EmployeeLoanController::DETAIL_RELATIONS))], Response::HTTP_CREATED);
    }

    // re-checked under the loan lock, because two adjustments can pass the request-level check together
    private function assertAmountAvailable(AdjustEmployeeLoanRequest $request, EmployeeLoan $loan): void
    {
        $amount = BigDecimal::of($request->validated('amount'));

        if ($amount->isGreaterThan(BigDecimal::of($loan->balance))) {
            throw ValidationException::withMessages(['amount' => AdjustEmployeeLoanRequest::EXCEEDS_BALANCE_MESSAGE]);
        }

        if ($amount->isGreaterThan($loan->calculateAvailableBalance())) {
            throw ValidationException::withMessages(['amount' => EmployeeLoan::EXCEEDS_AVAILABLE_MESSAGE]);
        }
    }
}
