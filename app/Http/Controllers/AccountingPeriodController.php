<?php

namespace App\Http\Controllers;

use App\Http\Requests\CloseAccountingPeriodRequest;
use App\Http\Requests\ReopenAccountingPeriodRequest;
use App\Http\Requests\ShowAccountingYearRequest;
use App\Models\AccountingPeriod;
use App\Models\YearEndClose;
use App\Support\AccountingYearBuilder;
use App\Support\PeriodCloseChecker;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class AccountingPeriodController extends Controller
{
    public const ALREADY_CLOSED_MESSAGE_FORMAT = 'The accounting period %s is already closed.';

    public const CLOSE_REFUSED_MESSAGE = 'The month cannot be closed. Resolve every blocker first.';

    public const WARNINGS_UNACKNOWLEDGED_MESSAGE = 'Review the warnings, then confirm to close the month.';

    public const NOT_CLOSED_MESSAGE_FORMAT = 'The accounting period %s is not closed.';

    public const YEAR_END_POSTED_MESSAGE_FORMAT = 'Undo the %d year-end close before reopening a month of that year.';

    public const NOT_LATEST_MESSAGE_FORMAT = 'Only the latest closed month, %s, can be reopened.';

    private const STATUS_ERROR_KEY = 'status';

    public function showYear(ShowAccountingYearRequest $request): JsonResponse
    {
        return $this->respondWithYear($request, (int) $request->validated('year'));
    }

    public function closePeriod(CloseAccountingPeriodRequest $request): JsonResponse
    {
        DB::transaction(fn () => $this->closeLocked($request), AccountingPeriod::TRANSACTION_ATTEMPTS);

        return $this->respondWithYear($request, (int) $request->validated('year'));
    }

    public function reopenPeriod(ReopenAccountingPeriodRequest $request): JsonResponse
    {
        DB::transaction(fn () => $this->reopenLocked($request), AccountingPeriod::TRANSACTION_ATTEMPTS);

        return $this->respondWithYear($request, (int) $request->validated('year'));
    }

    private function closeLocked(CloseAccountingPeriodRequest $request): void
    {
        $period = AccountingPeriod::lockForMonth((int) $request->validated('year'), (int) $request->validated('month'));

        if ($period->isClosed()) {
            throw ValidationException::withMessages([self::STATUS_ERROR_KEY => sprintf(self::ALREADY_CLOSED_MESSAGE_FORMAT, $period->getLabel())]);
        }

        $this->requireClosable($period, $request->boolean('acknowledge_warnings'));
        $period->forceFill(['status' => AccountingPeriod::STATUS_CLOSED, 'closed_by' => $request->user()->id, 'closed_at' => now()])->save();
    }

    private function requireClosable(AccountingPeriod $period, bool $isAcknowledged): void
    {
        $findings = (new PeriodCloseChecker($period))->check();

        if ($findings['blockers'] !== []) {
            $this->refuseClose(self::CLOSE_REFUSED_MESSAGE, $findings);
        }

        if ($findings['warnings'] !== [] && ! $isAcknowledged) {
            $this->refuseClose(self::WARNINGS_UNACKNOWLEDGED_MESSAGE, $findings);
        }
    }

    /** @param  array{blockers: list<array<string, mixed>>, warnings: list<array<string, mixed>>}  $findings */
    private function refuseClose(string $message, array $findings): never
    {
        // thrown, not returned, so the surrounding transaction rolls the lazy period row back
        throw new HttpResponseException(response()->json([
            'message' => $message,
            'blockers' => $findings['blockers'],
            'warnings' => $findings['warnings'],
        ], Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private function reopenLocked(ReopenAccountingPeriodRequest $request): void
    {
        $year = (int) $request->validated('year');
        $month = (int) $request->validated('month');
        // a month never closed has no row; the unsaved stand-in is open, so it is refused as not closed
        $period = AccountingPeriod::lockYear($year)->firstWhere('month', $month) ?? new AccountingPeriod(['year' => $year, 'month' => $month]);
        $this->requireReopenable($period, YearEndClose::lockCurrent($year));
        $period->forceFill([
            'status' => AccountingPeriod::STATUS_OPEN,
            'reopened_by' => $request->user()->id,
            'reopened_at' => now(),
            'reopen_reason' => $request->validated('reason'),
            'closed_by' => null,
            'closed_at' => null,
        ])->save();
    }

    private function requireReopenable(AccountingPeriod $period, ?YearEndClose $yearEndClose): void
    {
        $latestClosed = AccountingPeriod::findLatestClosed();
        $refusal = match (true) {
            ! $period->isClosed() => sprintf(self::NOT_CLOSED_MESSAGE_FORMAT, $period->getLabel()),
            $yearEndClose?->isPosted() === true => sprintf(self::YEAR_END_POSTED_MESSAGE_FORMAT, $period->year),
            $latestClosed->isNot($period) => sprintf(self::NOT_LATEST_MESSAGE_FORMAT, $latestClosed->getLabel()),
            default => null,
        };

        if ($refusal !== null) {
            throw ValidationException::withMessages([self::STATUS_ERROR_KEY => $refusal]);
        }
    }

    private function respondWithYear(Request $request, int $year): JsonResponse
    {
        return response()->json(['accounting_year' => (new AccountingYearBuilder($year, $request->user()))->build()]);
    }
}
