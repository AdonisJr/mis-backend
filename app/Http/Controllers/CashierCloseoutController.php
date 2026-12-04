<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListCloseoutsRequest;
use App\Http\Requests\ReopenCloseoutRequest;
use App\Http\Requests\SaveCloseoutCountsRequest;
use App\Http\Requests\ShowMyCloseoutDayRequest;
use App\Http\Requests\SubmitCloseoutRequest;
use App\Http\Resources\CashierCloseoutResource;
use App\Http\Resources\CashierCloseoutRowResource;
use App\Models\CashierCloseout;
use App\Models\CashierCloseoutDenomination;
use App\Support\BillingPosting;
use App\Support\CloseoutTotalsCalculator;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashierCloseoutController extends Controller
{
    use SearchesPaginatedLists;

    public const NOT_DRAFT_MESSAGE = 'Only a draft closeout can be changed or submitted.';

    public const REMARK_REQUIRED_MESSAGE = 'A remark is required when the count is over or short.';

    public const NOT_SUBMITTED_VERIFY_MESSAGE = 'Only a submitted closeout can be verified.';

    public const NOT_SUBMITTED_REOPEN_MESSAGE = 'Only a submitted closeout can be reopened.';

    private const MONEY_SCALE = 2;

    public function showMyDay(ShowMyCloseoutDayRequest $request): JsonResponse
    {
        $cashier = $request->user();
        $businessDate = $request->validated('business_date');
        $closeout = CashierCloseout::with(CashierCloseout::DETAIL_RELATIONS)
            ->where('cashier_id', $cashier->id)
            ->where('business_date', $businessDate)
            ->first() ?? CashierCloseout::buildUnsavedDraft($cashier, $businessDate);

        return response()->json(['cashier_closeout' => CashierCloseoutResource::make($closeout)]);
    }

    public function saveMyDayCounts(SaveCloseoutCountsRequest $request): JsonResponse
    {
        $closeout = DB::transaction(fn () => $this->saveCountsWithinLock($request), CashierCloseout::TRANSACTION_ATTEMPTS);

        return response()->json(['cashier_closeout' => CashierCloseoutResource::make($closeout)]);
    }

    public function submitMyDay(SubmitCloseoutRequest $request): JsonResponse
    {
        $closeout = DB::transaction(fn () => $this->submitWithinLock($request), CashierCloseout::TRANSACTION_ATTEMPTS);

        return response()->json(['cashier_closeout' => CashierCloseoutResource::make($closeout)]);
    }

    public function listMyCloseouts(Request $request): JsonResponse
    {
        $closeoutPage = CashierCloseout::with(CashierCloseout::ROW_RELATIONS)
            ->where('cashier_id', $request->user()->id)
            ->orderByDesc('business_date')
            ->orderByDesc('id')
            ->paginate();

        return response()->json([
            'cashier_closeouts' => CashierCloseoutRowResource::collection($closeoutPage->getCollection()),
            'meta' => $this->buildPageMeta($closeoutPage),
        ]);
    }

    public function listCloseouts(ListCloseoutsRequest $request): JsonResponse
    {
        $closeoutPage = CashierCloseout::with(CashierCloseout::ROW_RELATIONS)
            // whereDate: the stored date may carry a time part, which would drop the inclusive end day
            ->when($request->filled('date_from'), fn (Builder $query) => $query->whereDate('business_date', '>=', $request->validated('date_from')))
            ->when($request->filled('date_to'), fn (Builder $query) => $query->whereDate('business_date', '<=', $request->validated('date_to')))
            ->when($request->filled('cashier_id'), fn (Builder $query) => $query->where('cashier_id', $request->validated('cashier_id')))
            ->when($request->filled('status'), fn (Builder $query) => $query->where('status', $request->validated('status')))
            ->orderByDesc('business_date')
            ->orderByDesc('id')
            ->paginate();

        return response()->json([
            'cashier_closeouts' => CashierCloseoutRowResource::collection($closeoutPage->getCollection()),
            'meta' => $this->buildPageMeta($closeoutPage),
        ]);
    }

    public function showCloseout(int $id): JsonResponse
    {
        $closeout = CashierCloseout::with(CashierCloseout::DETAIL_RELATIONS)->findOrFail($id);

        return response()->json(['cashier_closeout' => CashierCloseoutResource::make($closeout)]);
    }

    public function verifyCloseout(Request $request, int $id): JsonResponse
    {
        $closeout = DB::transaction(fn () => $this->verifyWithinLock($request, $id), CashierCloseout::TRANSACTION_ATTEMPTS);

        return response()->json(['cashier_closeout' => CashierCloseoutResource::make($closeout)]);
    }

    public function reopenCloseout(ReopenCloseoutRequest $request, int $id): JsonResponse
    {
        $closeout = DB::transaction(fn () => $this->reopenWithinLock($request, $id), CashierCloseout::TRANSACTION_ATTEMPTS);

        return response()->json(['cashier_closeout' => CashierCloseoutResource::make($closeout)]);
    }

    protected function getSearchColumns(): array
    {
        return [];
    }

    private function lockDraftForDay(Request $request): CashierCloseout
    {
        $cashier = $request->user();
        $businessDate = $request->validated('business_date');
        $closeout = CashierCloseout::lockForDay($cashier->id, $businessDate) ?? CashierCloseout::buildUnsavedDraft($cashier, $businessDate);

        if (! $closeout->isDraft()) {
            throw ValidationException::withMessages(['status' => self::NOT_DRAFT_MESSAGE]);
        }

        return $closeout;
    }

    private function saveCountsWithinLock(SaveCloseoutCountsRequest $request): CashierCloseout
    {
        $closeout = $this->lockDraftForDay($request);
        $quantitiesByCode = $request->validated('denominations');
        $closeout->forceFill([
            'counted_cash_total' => (string) CloseoutTotalsCalculator::sumCountedCash($quantitiesByCode),
            'counted_check_total' => (string) BigDecimal::of((string) $request->validated('counted_check_total'))->toScale(self::MONEY_SCALE),
        ])->save();
        $closeout->denominations()->delete();
        $closeout->denominations()->createMany(array_map(
            fn (string $code) => ['denomination' => $code, 'quantity' => (int) ($quantitiesByCode[$code] ?? 0)],
            CashierCloseoutDenomination::CODES,
        ));

        return $closeout->load(CashierCloseout::DETAIL_RELATIONS);
    }

    private function submitWithinLock(SubmitCloseoutRequest $request): CashierCloseout
    {
        $closeout = $this->lockDraftForDay($request);
        // recomputed under the lock: a payment may have been recorded since the cashier last looked
        $dayPayments = CloseoutTotalsCalculator::listDayPayments($closeout);
        $expected = CloseoutTotalsCalculator::buildExpected($dayPayments);
        $overShort = CloseoutTotalsCalculator::calculateOverShort($closeout, $expected);

        if (! $overShort->isZero() && blank($request->validated('remark'))) {
            throw ValidationException::withMessages(['remark' => self::REMARK_REQUIRED_MESSAGE]);
        }

        $closeout->forceFill([
            'status' => CashierCloseout::STATUS_SUBMITTED,
            'expected_snapshot' => $expected,
            'over_short' => (string) $overShort,
            'remark' => $request->validated('remark'),
            'submitted_at' => now(),
            'submitted_by' => $request->user()->id,
            'is_changed_after_close' => false,
        ])->save();

        return $closeout->assignDayPayments($dayPayments)->load(CashierCloseout::DETAIL_RELATIONS);
    }

    private function verifyWithinLock(Request $request, int $id): CashierCloseout
    {
        $closeout = CashierCloseout::lockForUpdate()->findOrFail($id);

        if (! $closeout->isSubmitted()) {
            throw ValidationException::withMessages(['status' => self::NOT_SUBMITTED_VERIFY_MESSAGE]);
        }

        $closeout->forceFill([
            'status' => CashierCloseout::STATUS_VERIFIED,
            'verified_at' => now(),
            'verified_by' => $request->user()->id,
            'is_fully_deposited' => $closeout->calculateCountedTotal()->isZero(),
        ])->save();
        $closeout->load(CashierCloseout::DETAIL_RELATIONS);
        // posting never blocks verification: a refusal leaves the over/short in the unposted events
        (new BillingPosting($request->user()))->postCloseoutOverShort($closeout);

        return $closeout;
    }

    private function reopenWithinLock(ReopenCloseoutRequest $request, int $id): CashierCloseout
    {
        $closeout = CashierCloseout::lockForUpdate()->findOrFail($id);

        if (! $closeout->isSubmitted()) {
            throw ValidationException::withMessages(['status' => self::NOT_SUBMITTED_REOPEN_MESSAGE]);
        }

        $closeout->forceFill([
            'status' => CashierCloseout::STATUS_DRAFT,
            'expected_snapshot' => null,
            'over_short' => null,
            'reopened_at' => now(),
            'reopened_by' => $request->user()->id,
            'reopen_reason' => $request->validated('reason'),
        ])->save();

        return $closeout->load(CashierCloseout::DETAIL_RELATIONS);
    }
}
