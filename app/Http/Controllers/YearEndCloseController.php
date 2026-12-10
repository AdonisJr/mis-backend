<?php

namespace App\Http\Controllers;

use App\Http\Requests\UndoYearEndCloseRequest;
use App\Http\Requests\YearEndCloseRequest;
use App\Models\AccountingPeriod;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\YearEndClose;
use App\Support\AccountingYearBuilder;
use App\Support\JournalPosting;
use App\Support\YearEndClosingBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class YearEndCloseController extends Controller
{
    public const MONTHS_OPEN_MESSAGE_FORMAT = 'Close all 12 months of %d first.';

    public const ALREADY_PREPARED_MESSAGE_FORMAT = 'The %d year-end close is already prepared.';

    public const ALREADY_POSTED_MESSAGE_FORMAT = 'The %d year-end close is already posted.';

    public const NOTHING_TO_CLOSE_MESSAGE_FORMAT = 'There are no revenue or expense balances to close for %d.';

    public const NOT_PREPARED_MESSAGE_FORMAT = 'There is no prepared year-end close for %d.';

    public const SELF_POST_MESSAGE = 'The preparer cannot post this year-end close. Another admin must post it.';

    public const MAPPING_MISSING_MESSAGE = 'Map the retained_earnings posting purpose to an account first.';

    public const LEDGER_CHANGED_MESSAGE = 'The ledger changed since this close was prepared. Prepare it again.';

    public const NOT_POSTED_MESSAGE_FORMAT = 'There is no posted year-end close for %d.';

    public const NOT_LATEST_YEAR_MESSAGE_FORMAT = 'Only the latest closed year, %d, can have its year-end close undone.';

    private const STATUS_ERROR_KEY = 'status';

    public function prepareClose(YearEndCloseRequest $request): JsonResponse
    {
        DB::transaction(fn () => $this->prepareLocked($request), YearEndClose::TRANSACTION_ATTEMPTS);

        return $this->respondWithYear($request, (int) $request->validated('year'));
    }

    public function postClose(YearEndCloseRequest $request): JsonResponse
    {
        DB::transaction(fn () => $this->postLocked($request), YearEndClose::TRANSACTION_ATTEMPTS);

        return $this->respondWithYear($request, (int) $request->validated('year'));
    }

    public function undoClose(UndoYearEndCloseRequest $request): JsonResponse
    {
        DB::transaction(fn () => $this->undoLocked($request), YearEndClose::TRANSACTION_ATTEMPTS);

        return $this->respondWithYear($request, (int) $request->validated('year'));
    }

    private function prepareLocked(YearEndCloseRequest $request): void
    {
        $year = (int) $request->validated('year');
        $current = $this->lockYearState($year);
        $this->requireAllMonthsClosed($year);
        $this->requireNotPreparedOrPosted($current);
        $closingBuilder = new YearEndClosingBuilder($year);
        $this->requireBalances($closingBuilder, $year);
        $preview = $closingBuilder->build();
        $close = new YearEndClose(['year' => $year]);
        $close->forceFill([
            'prepared_by' => $request->user()->id,
            'prepared_at' => now(),
            'net_income' => $preview['net_income'],
            'lines_digest' => YearEndClosingBuilder::buildDigest($preview['lines']),
        ])->save();
    }

    private function requireNotPreparedOrPosted(?YearEndClose $current): void
    {
        $refusal = match (true) {
            $current?->isPrepared() === true => sprintf(self::ALREADY_PREPARED_MESSAGE_FORMAT, $current->year),
            $current?->isPosted() === true => sprintf(self::ALREADY_POSTED_MESSAGE_FORMAT, $current->year),
            default => null,
        };

        if ($refusal !== null) {
            throw ValidationException::withMessages([self::STATUS_ERROR_KEY => $refusal]);
        }
    }

    private function postLocked(YearEndCloseRequest $request): void
    {
        $year = (int) $request->validated('year');
        $close = $this->lockYearState($year);
        $this->requirePreparedBy($close, $request);
        $this->requireAllMonthsClosed($year);
        $closingBuilder = new YearEndClosingBuilder($year);
        $preview = $this->requireClosablePreview($closingBuilder, $year);

        if (YearEndClosingBuilder::buildDigest($preview['lines']) !== $close->lines_digest) {
            throw ValidationException::withMessages(['year_end' => self::LEDGER_CHANGED_MESSAGE]);
        }

        $entry = $this->saveClosingEntry($close, $request);
        $entry->lines()->createMany(JournalLine::buildRows($this->mapClosingLines($preview['lines'])));
        $postedEntry = JournalPosting::post($entry, $request->user());
        $close->forceFill([
            'status' => YearEndClose::STATUS_POSTED,
            'posted_by' => $request->user()->id,
            'posted_at' => now(),
            'journal_entry_id' => $postedEntry->id,
        ])->save();
    }

    private function requirePreparedBy(?YearEndClose $close, YearEndCloseRequest $request): void
    {
        $year = (int) $request->validated('year');

        if ($close?->isPosted() === true) {
            throw ValidationException::withMessages([self::STATUS_ERROR_KEY => sprintf(self::ALREADY_POSTED_MESSAGE_FORMAT, $year)]);
        }

        if ($close === null || ! $close->isPrepared()) {
            throw ValidationException::withMessages([self::STATUS_ERROR_KEY => sprintf(self::NOT_PREPARED_MESSAGE_FORMAT, $year)]);
        }

        if ($close->prepared_by === (int) $request->user()->id) {
            throw ValidationException::withMessages(['poster' => self::SELF_POST_MESSAGE]);
        }
    }

    /** @return array{net_income: string, retained_earnings_account: array<string, mixed>|null, lines: list<array<string, mixed>>} */
    private function requireClosablePreview(YearEndClosingBuilder $closingBuilder, int $year): array
    {
        $preview = $closingBuilder->build();

        if ($preview['retained_earnings_account'] === null) {
            throw ValidationException::withMessages(['retained_earnings' => self::MAPPING_MISSING_MESSAGE]);
        }

        $this->requireBalances($closingBuilder, $year);

        return $preview;
    }

    private function saveClosingEntry(YearEndClose $close, YearEndCloseRequest $request): JournalEntry
    {
        $entry = JournalEntry::buildForYearEndClose($close);
        $entry->forceFill([
            'description' => sprintf(YearEndClose::ENTRY_DESCRIPTION_FORMAT, $close->year),
            'created_by' => $request->user()->id,
        ])->save();

        return $entry;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{account_id: int, debit: string, credit: string}>
     */
    private function mapClosingLines(array $lines): array
    {
        return array_map(fn (array $line) => [
            'account_id' => $line['account']['id'],
            'debit' => $line['debit'],
            'credit' => $line['credit'],
        ], $lines);
    }

    private function undoLocked(UndoYearEndCloseRequest $request): void
    {
        $year = (int) $request->validated('year');
        $close = $this->lockYearState($year);
        $this->requirePosted($close, $year);
        $reversal = JournalEntry::buildForYearEndClose($close);
        $reversal->forceFill(['reversal_of_id' => $close->journal_entry_id, 'reversal_reason' => $request->validated('reason')]);
        $postedReversal = JournalPosting::reverse($reversal, $request->user());
        $close->forceFill([
            'status' => YearEndClose::STATUS_UNDONE,
            'undone_by' => $request->user()->id,
            'undone_at' => now(),
            'undo_reason' => $request->validated('reason'),
            'reversal_entry_id' => $postedReversal->id,
        ])->save();
    }

    private function requirePosted(?YearEndClose $close, int $year): void
    {
        $latestPostedYear = YearEndClose::findLatestPostedYear();
        $refusal = match (true) {
            $close === null || ! $close->isPosted() => sprintf(self::NOT_POSTED_MESSAGE_FORMAT, $year),
            $latestPostedYear !== $year => sprintf(self::NOT_LATEST_YEAR_MESSAGE_FORMAT, $latestPostedYear),
            default => null,
        };

        if ($refusal !== null) {
            throw ValidationException::withMessages([self::STATUS_ERROR_KEY => $refusal]);
        }
    }

    /** Period rows first, then the year's current close row: the order every year-end write takes. */
    private function lockYearState(int $year): ?YearEndClose
    {
        AccountingPeriod::lockYear($year);

        return YearEndClose::lockCurrent($year);
    }

    private function requireAllMonthsClosed(int $year): void
    {
        $closedCount = AccountingPeriod::closed()->where('year', $year)->count();

        if ($closedCount !== AccountingPeriod::MONTHS_PER_YEAR) {
            throw ValidationException::withMessages([self::STATUS_ERROR_KEY => sprintf(self::MONTHS_OPEN_MESSAGE_FORMAT, $year)]);
        }
    }

    private function requireBalances(YearEndClosingBuilder $closingBuilder, int $year): void
    {
        if ($closingBuilder->hasBalances()) {
            return;
        }

        throw ValidationException::withMessages([self::STATUS_ERROR_KEY => sprintf(self::NOTHING_TO_CLOSE_MESSAGE_FORMAT, $year)]);
    }

    private function respondWithYear(Request $request, int $year): JsonResponse
    {
        return response()->json(['accounting_year' => (new AccountingYearBuilder($year, $request->user()))->build()]);
    }
}
