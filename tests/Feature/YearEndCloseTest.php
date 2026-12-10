<?php

namespace Tests\Feature;

use App\Http\Controllers\JournalEntryController;
use App\Http\Controllers\YearEndCloseController;
use App\Models\AccountingPeriod;
use App\Models\JournalEntry;
use App\Models\PostingMapping;
use App\Models\YearEndClose;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithAccountingPeriods;
use Tests\TestCase;

class YearEndCloseTest extends TestCase
{
    use InteractsWithAccountingPeriods;
    use RefreshDatabase;

    private const PREVIEW_LINES = [
        ['4010', '10000.00', '0.00'],
        ['4090', '0.00', '500.00'],
        ['4100', '300.00', '0.00'],
        ['5030', '0.00', '2000.00'],
        ['3020', '0.00', '7800.00'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPeriodFixtures();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function provideBadYearBodies(): array
    {
        return ['missing year' => [[]], 'year below the minimum' => [['year' => 1999]], 'year not a number' => [['year' => 'abc']]];
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function provideBadUndoReasons(): array
    {
        return ['missing reason' => [[]], 'reason over 500 characters' => [['reason' => str_repeat('x', 501)]]];
    }

    /**
     * @return list<array{string, string, string}> account code, debit, credit
     */
    private function listLineSpecs(JournalEntry $entry): array
    {
        return $entry->lines()->with('account')->get()
            ->map(fn ($line) => [$line->account->code, $line->debit, $line->credit])
            ->sortBy(fn (array $spec) => array_search($spec[0], array_column(self::PREVIEW_LINES, 0), true))
            ->values()
            ->all();
    }

    private function prepareYear(int $year = 2030): void
    {
        $this->sendYearEnd(self::PREPARE_URL, $this->accountantToken, ['year' => $year])->assertOk();
    }

    private function fetchClosingEntry(int $year = 2030): JournalEntry
    {
        $entryId = $this->fetchYear($this->adminToken, $year)->json('accounting_year.year_end_close.journal_entry.id');

        return JournalEntry::findOrFail($entryId);
    }

    public function test_prepare_is_refused_while_a_month_is_open(): void
    {
        $this->seedYearLedger();
        foreach (range(1, 11) as $month) {
            $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => $month])->assertOk();
        }

        $this->sendYearEnd(self::PREPARE_URL, $this->accountantToken, ['year' => 2030])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => sprintf(YearEndCloseController::MONTHS_OPEN_MESSAGE_FORMAT, 2030)]);
        $this->assertSame(0, YearEndClose::count());
    }

    public function test_accountant_prepares_a_close_with_the_closing_preview(): void
    {
        $this->seedYearLedger();
        $this->closeAllMonths(2030);

        $yearResponse = $this->sendYearEnd(self::PREPARE_URL, $this->accountantToken, ['year' => 2030])->assertOk();

        $yearEndClose = $yearResponse->json('accounting_year.year_end_close');
        $preview = $yearResponse->json('accounting_year.closing_preview');
        $this->assertSame(self::YEAR_END_KEYS, array_keys($yearEndClose));
        $this->assertSame(['prepared', null, false, false], [$yearEndClose['status'], $yearEndClose['journal_entry'], $yearEndClose['can_post'], $yearEndClose['can_undo']]);
        $this->assertSame(self::PREVIEW_KEYS, array_keys($preview));
        $this->assertSame(['3020', self::NET_INCOME], [$preview['retained_earnings_account']['code'], $preview['net_income']]);
        $this->assertSame(self::PREVIEW_LINES, array_map(fn (array $line) => [$line['account']['code'], $line['debit'], $line['credit']], $preview['lines']));
        $yearResponse->assertJsonPath('accounting_year.can_prepare_year_end', false);
    }

    public function test_preparing_twice_is_refused(): void
    {
        $this->seedYearLedger();
        $this->closeAllMonths(2030);
        $this->prepareYear();

        $this->sendYearEnd(self::PREPARE_URL, $this->accountantToken, ['year' => 2030])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => sprintf(YearEndCloseController::ALREADY_PREPARED_MESSAGE_FORMAT, 2030)]);
        $this->assertSame(1, YearEndClose::count());
    }

    public function test_post_creates_one_locked_closing_entry_that_zeroes_the_statement_accounts(): void
    {
        $this->closeYearWithLedger(2030);

        $entry = $this->fetchClosingEntry();

        $this->assertSame(1, JournalEntry::where('source', JournalEntry::SOURCE_YEAR_END_CLOSE)->count());
        $this->assertSame([JournalEntry::SOURCE_YEAR_END_CLOSE, '2030-12-31', 'Year-end close 2030', JournalEntry::STATUS_POSTED], [$entry->source, $entry->entry_date->toDateString(), $entry->description, $entry->status]);
        $this->assertSame(self::PREVIEW_LINES, $this->listLineSpecs($entry));
        $this->assertSame(YearEndClose::firstOrFail()->id, $entry->source_id);
        $trialRows = $this->fetchReport('trial-balance', 'as_of=2030-12-31')->json('trial_balance.rows');
        $listedCodes = array_map('strval', array_column($trialRows, 'code'));
        $this->assertSame(['1010', '3020'], array_values(array_intersect($listedCodes, ['1010', '3020', '4010', '4090', '4100', '5030'])));
        $this->fetchYear($this->adminToken, 2030)->assertJsonPath('accounting_year.year_end_close.status', 'posted');
    }

    public function test_net_income_moved_to_retained_earnings_matches_the_income_statement(): void
    {
        $this->closeYearWithLedger(2030);

        $statementIncome = $this->fetchReport('income-statement', 'from=2030-01-01&to=2030-12-31')->json('income_statement.net_income');
        $retainedLine = $this->fetchClosingEntry()->lines()->whereHas('account', fn ($query) => $query->where('code', '3020'))->firstOrFail();

        $this->assertSame([self::NET_INCOME, self::NET_INCOME, '0.00'], [$statementIncome, $retainedLine->credit, $retainedLine->debit]);
    }

    public function test_a_net_loss_year_debits_retained_earnings(): void
    {
        $this->postManualEntry('2030-06-20', [['5030', '1000.00', self::ZERO], ['1010', self::ZERO, '1000.00']]);
        $this->closeAllMonths(2030);
        $this->prepareYear();
        $this->sendYearEnd(self::POST_YEAR_END_URL, $this->adminToken, ['year' => 2030])->assertOk();

        $this->assertSame([['3020', '1000.00', '0.00'], ['5030', '0.00', '1000.00']], collect($this->listLineSpecs($this->fetchClosingEntry()))->sortBy(0)->values()->all());
    }

    public function test_closing_entry_is_locked(): void
    {
        $this->closeYearWithLedger(2030);
        $entry = $this->fetchClosingEntry();
        $entryUrl = self::JOURNAL_ENTRIES_URL.'/'.$entry->id;
        $lockedErrors = ['entry' => JournalEntryController::YEAR_END_LOCKED_MESSAGE];
        $putBody = ['entry_date' => '2030-12-31', 'description' => 'Edit', 'lines' => [
            ['account_id' => $this->findAccountByCode('1010')->id, 'debit' => '100.00'],
            ['account_id' => $this->findAccountByCode('4010')->id, 'credit' => '100.00'],
        ]];

        $this->sendAs($this->adminToken, 'PUT', $entryUrl, $putBody)->assertUnprocessable()->assertJsonValidationErrors($lockedErrors);
        $this->sendAs($this->adminToken, 'DELETE', $entryUrl)->assertUnprocessable()->assertJsonValidationErrors($lockedErrors);
        $this->sendAs($this->adminToken, 'POST', $entryUrl.'/reverse', ['reason' => 'Manual undo', 'date' => '2030-12-31'])->assertUnprocessable()->assertJsonValidationErrors($lockedErrors);
        $this->sendAs($this->adminToken, 'GET', $entryUrl)
            ->assertOk()
            ->assertJsonPath('journal_entry.can_reverse', false)
            ->assertJsonPath('journal_entry.source', 'year_end_close')
            ->assertJsonPath('journal_entry.source_link', ['type' => 'year_end_close', 'id' => 2030]);
    }

    public function test_journal_list_filters_by_the_year_end_source(): void
    {
        $this->closeYearWithLedger(2030);

        $rows = $this->sendAs($this->adminToken, 'GET', self::JOURNAL_ENTRIES_URL.'?source=year_end_close')->assertOk()->json('journal_entries');

        $this->assertSame([$this->fetchClosingEntry()->id], array_column($rows, 'id'));
        $this->assertSame(['type' => 'year_end_close', 'id' => 2030], $rows[0]['source_link']);
    }

    public function test_unmapped_retained_earnings_refuses_the_post(): void
    {
        $this->seedYearLedger();
        $this->closeAllMonths(2030);
        $this->prepareYear();
        $this->unmapPurpose('retained_earnings');
        $numbersUsed = (int) DB::table('receipt_counters')->where('series', 'journal_voucher')->value('last_number');

        $this->sendYearEnd(self::POST_YEAR_END_URL, $this->adminToken, ['year' => 2030])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['retained_earnings' => YearEndCloseController::MAPPING_MISSING_MESSAGE]);

        $this->assertSame(YearEndClose::STATUS_PREPARED, YearEndClose::firstOrFail()->status);
        $this->assertSame(0, JournalEntry::where('source', JournalEntry::SOURCE_YEAR_END_CLOSE)->count());
        $this->assertSame($numbersUsed, (int) DB::table('receipt_counters')->where('series', 'journal_voucher')->value('last_number'));
        $this->assertSame(16, PostingMapping::count());
    }

    public function test_a_year_with_nothing_to_close_cannot_be_prepared(): void
    {
        $this->closeAllMonths(2030);

        $this->sendYearEnd(self::PREPARE_URL, $this->accountantToken, ['year' => 2030])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => sprintf(YearEndCloseController::NOTHING_TO_CLOSE_MESSAGE_FORMAT, 2030)]);
    }

    public function test_undo_posts_a_linked_reversal_and_a_new_prepare_inserts_a_new_row(): void
    {
        $this->closeYearWithLedger(2030);
        $original = $this->fetchClosingEntry();

        $undoResponse = $this->sendYearEnd(self::UNDO_URL, $this->adminToken, ['year' => 2030, 'reason' => 'Audit adjustment'])->assertOk();

        $yearEndClose = $undoResponse->json('accounting_year.year_end_close');
        $reversal = JournalEntry::findOrFail($yearEndClose['reversal_entry']['id']);
        $this->assertSame(['undone', 'Audit adjustment', false], [$yearEndClose['status'], $yearEndClose['undo_reason'], $yearEndClose['can_undo']]);
        $this->assertSame([$original->id, '2030-12-31', 'Audit adjustment', JournalEntry::SOURCE_YEAR_END_CLOSE], [$reversal->reversal_of_id, $reversal->entry_date->toDateString(), $reversal->reversal_reason, $reversal->source]);
        $this->assertSame($reversal->id, $original->refresh()->reversed_by_id);
        $this->assertSame(0, (int) AccountingPeriod::where('year', 2030)->where('status', 'open')->count());
        $undoResponse->assertJsonPath('accounting_year.can_prepare_year_end', true);

        $this->prepareYear();

        $this->assertSame(2, YearEndClose::count());
        $this->fetchYear($this->adminToken, 2030)->assertJsonPath('accounting_year.year_end_close.status', 'prepared');
    }

    public function test_only_the_latest_posted_year_undoes(): void
    {
        $this->closeYearWithLedger(2030);
        $this->travelTo(CarbonImmutable::parse('2032-02-10 10:00:00', self::PERIOD_MANILA));
        $this->closeYearWithLedger(2031);

        $this->sendYearEnd(self::UNDO_URL, $this->adminToken, ['year' => 2030, 'reason' => 'Too late'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => sprintf(YearEndCloseController::NOT_LATEST_YEAR_MESSAGE_FORMAT, 2031)]);
        $this->fetchYear($this->adminToken, 2030)->assertJsonPath('accounting_year.year_end_close.can_undo', false);
        $this->sendYearEnd(self::UNDO_URL, $this->adminToken, ['year' => 2031, 'reason' => 'Latest first'])->assertOk();
    }

    public function test_undo_of_a_prepared_close_is_refused(): void
    {
        $this->seedYearLedger();
        $this->closeAllMonths(2030);
        $this->prepareYear();

        $this->sendYearEnd(self::UNDO_URL, $this->adminToken, ['year' => 2030, 'reason' => 'Nothing posted'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => sprintf(YearEndCloseController::NOT_POSTED_MESSAGE_FORMAT, 2030)]);
    }

    public function test_post_is_refused_after_a_month_reopens(): void
    {
        $this->seedYearLedger();
        $this->closeAllMonths(2030);
        $this->prepareYear();
        $this->reopenMonth($this->adminToken, ['year' => 2030, 'month' => 12, 'reason' => 'Missed accrual'])->assertOk();

        $this->sendYearEnd(self::POST_YEAR_END_URL, $this->adminToken, ['year' => 2030])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => sprintf(YearEndCloseController::MONTHS_OPEN_MESSAGE_FORMAT, 2030)]);
        $this->assertSame(0, JournalEntry::where('source', JournalEntry::SOURCE_YEAR_END_CLOSE)->count());
    }

    public function test_post_refuses_when_the_ledger_changed_after_prepare(): void
    {
        $this->seedYearLedger();
        $this->closeAllMonths(2030);
        $this->prepareYear();
        $this->reopenMonth($this->adminToken, ['year' => 2030, 'month' => 12, 'reason' => 'Missed accrual'])->assertOk();
        $this->postManualEntry('2030-12-10', [['1010', '400.00', self::ZERO], ['4010', self::ZERO, '400.00']]);
        $this->closeMonth($this->adminToken, ['year' => 2030, 'month' => 12])->assertOk();

        $this->sendYearEnd(self::POST_YEAR_END_URL, $this->adminToken, ['year' => 2030])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['year_end' => YearEndCloseController::LEDGER_CHANGED_MESSAGE]);
        $this->assertSame(YearEndClose::STATUS_PREPARED, YearEndClose::firstOrFail()->status);
        $this->assertSame(0, JournalEntry::where('source', JournalEntry::SOURCE_YEAR_END_CLOSE)->count());
    }

    /**
     * @param  array<string, mixed>  $reasonFields
     */
    #[DataProvider('provideBadUndoReasons')]
    public function test_undo_rejects_bad_reason(array $reasonFields): void
    {
        $this->sendYearEnd(self::UNDO_URL, $this->adminToken, ['year' => 2030, ...$reasonFields])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
    }

    /**
     * @param  array<string, mixed>  $yearBody
     */
    #[DataProvider('provideBadYearBodies')]
    public function test_year_end_rejects_bad_year(array $yearBody): void
    {
        $this->sendYearEnd(self::PREPARE_URL, $this->accountantToken, $yearBody)->assertUnprocessable()->assertJsonValidationErrors('year');
    }
}
