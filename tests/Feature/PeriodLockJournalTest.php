<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\InteractsWithAccountingPeriods;
use Tests\TestCase;

class PeriodLockJournalTest extends TestCase
{
    use InteractsWithAccountingPeriods;
    use RefreshDatabase;

    private const MARCH_CLOSED_MESSAGE = 'The accounting period March 2030 is closed.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPeriodFixtures();
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(string $entryDate): array
    {
        return [
            'entry_date' => $entryDate,
            'description' => 'Lock test entry',
            'lines' => [
                ['account_id' => $this->findAccountByCode('1010')->id, 'debit' => '100.00'],
                ['account_id' => $this->findAccountByCode('4010')->id, 'credit' => '100.00'],
            ],
        ];
    }

    private function countJournalNumbersUsed(): int
    {
        return (int) DB::table('receipt_counters')->where('series', 'journal_voucher')->value('last_number');
    }

    public function test_create_in_a_closed_month_is_refused(): void
    {
        $this->closeMonthDirectly(2030, 3);

        $this->sendAs($this->adminToken, 'POST', self::JOURNAL_ENTRIES_URL, $this->buildPayload('2030-03-31'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['entry_date' => self::MARCH_CLOSED_MESSAGE]);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_update_to_a_closed_date_is_refused(): void
    {
        $draftId = $this->createDraftOn('2030-04-10');
        $this->closeMonthDirectly(2030, 3);

        $this->sendAs($this->adminToken, 'PUT', self::JOURNAL_ENTRIES_URL.'/'.$draftId, $this->buildPayload('2030-03-10'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['entry_date' => self::MARCH_CLOSED_MESSAGE]);
    }

    public function test_update_of_a_draft_stored_in_a_closed_month_is_refused(): void
    {
        $draftId = $this->createDraftOn('2030-03-10');
        $this->closeMonthDirectly(2030, 3);

        $this->sendAs($this->adminToken, 'PUT', self::JOURNAL_ENTRIES_URL.'/'.$draftId, $this->buildPayload('2030-04-10'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['entry_date' => self::MARCH_CLOSED_MESSAGE]);
        $this->assertSame('2030-03-10', JournalEntry::findOrFail($draftId)->entry_date->toDateString());
    }

    public function test_post_of_a_draft_dated_in_a_closed_month_is_refused(): void
    {
        $draftId = $this->createDraftOn('2030-03-10');
        $this->closeMonthDirectly(2030, 3);

        $this->sendAs($this->adminToken, 'POST', self::JOURNAL_ENTRIES_URL.'/'.$draftId.'/post')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['entry' => self::MARCH_CLOSED_MESSAGE]);

        $this->assertSame(JournalEntry::STATUS_DRAFT, JournalEntry::findOrFail($draftId)->status);
        $this->assertNull(JournalEntry::findOrFail($draftId)->number);
        $this->assertSame(0, $this->countJournalNumbersUsed());
    }

    public function test_reversal_dated_in_a_closed_month_is_refused(): void
    {
        $entryId = $this->postManualEntry('2030-02-10', [['1010', '100.00', self::ZERO], ['4010', self::ZERO, '100.00']]);
        $this->closeMonthDirectly(2030, 3);
        $numbersUsed = $this->countJournalNumbersUsed();

        $this->sendAs($this->adminToken, 'POST', self::JOURNAL_ENTRIES_URL.'/'.$entryId.'/reverse', ['reason' => 'Wrong month', 'date' => '2030-03-15'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date' => self::MARCH_CLOSED_MESSAGE]);
        $this->assertSame($numbersUsed, $this->countJournalNumbersUsed());
        $this->assertNull(JournalEntry::findOrFail($entryId)->reversed_by_id);
    }

    public function test_reversing_a_closed_month_entry_on_an_open_date_is_allowed(): void
    {
        $entryId = $this->postManualEntry('2030-03-10', [['1010', '100.00', self::ZERO], ['4010', self::ZERO, '100.00']]);
        $this->closeMonthDirectly(2030, 3);

        $this->sendAs($this->adminToken, 'POST', self::JOURNAL_ENTRIES_URL.'/'.$entryId.'/reverse', ['reason' => 'Correction', 'date' => '2030-04-05'])
            ->assertCreated()
            ->assertJsonPath('journal_entry.entry_date', '2030-04-05');
    }

    public function test_deleting_a_draft_in_a_closed_month_is_allowed(): void
    {
        $draftId = $this->createDraftOn('2030-03-10');
        $this->closeMonthDirectly(2030, 3);

        $this->sendAs($this->adminToken, 'DELETE', self::JOURNAL_ENTRIES_URL.'/'.$draftId)->assertNoContent();
        $this->assertNull(JournalEntry::find($draftId));
    }
}
