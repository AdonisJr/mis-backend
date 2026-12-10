<?php

namespace Tests\Feature;

use App\Http\Controllers\JournalEntryController;
use App\Models\AccountingPeriod;
use App\Models\CashierCloseout;
use App\Models\JournalEntry;
use App\Models\PostingMapping;
use App\Models\User;
use App\Support\UnpostedEventFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithCloseouts;
use Tests\TestCase;

class CloseoutPostingTest extends TestCase
{
    use InteractsWithCloseouts;
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $assessment;

    private string $cashierToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAssessmentFixtures();
        $this->assessment = $this->assessForPayments(self::TUITION_AMOUNT, ['2030-08-15', '2030-09-15']);
        $this->cashierToken = $this->createCashierToken();
        $this->freezeBusinessDay();
    }

    public function test_a_shortage_posts_cash_short_over_against_cash_on_hand(): void
    {
        $this->payOnBusinessDay($this->cashierToken, '10.00');
        $closeout = $this->createVerifiedCloseout($this->cashierToken, []);
        $entry = $this->findSourceEntry(JournalEntry::SOURCE_CASHIER_CLOSEOUT, $closeout->id);
        $cashierName = User::where('email', self::CASHIER_EMAIL)->value('name');

        $this->assertSame(['5110' => ['10.00', '0.00'], '1010' => ['0.00', '10.00']], $this->mapLinesByCode($entry));
        $this->assertSame([self::BUSINESS_DATE, null, 'Cash short — '.$cashierName.', '.self::BUSINESS_DATE], [$entry->entry_date->toDateString(), $entry->reference, $entry->description]);
        $this->assertSame(JournalEntry::SOURCE_CASHIER_CLOSEOUT, $entry->source);
        $this->assertTrue($entry->isPosted());
    }

    public function test_an_overage_posts_cash_on_hand_against_cash_short_over(): void
    {
        $closeout = $this->createVerifiedCloseout($this->cashierToken, ['coin_10' => 1]);
        $entry = $this->findSourceEntry(JournalEntry::SOURCE_CASHIER_CLOSEOUT, $closeout->id);

        $this->assertSame(['1010' => ['10.00', '0.00'], '5110' => ['0.00', '10.00']], $this->mapLinesByCode($entry));
        $this->assertStringStartsWith('Cash over — ', $entry->description);
    }

    public function test_a_zero_over_short_posts_nothing_and_is_not_unposted(): void
    {
        $this->createVerifiedCloseout($this->cashierToken, []);

        $this->assertSame(0, JournalEntry::where('source_type', JournalEntry::SOURCE_CASHIER_CLOSEOUT)->count());
        $this->fetchUnposted($this->adminToken)->assertOk()->assertJsonPath('meta.total', 0);
    }

    /** Defensive: unreachable through the close API (month_not_ended), kept to prove the lock. */
    public function test_verify_in_a_closed_month_succeeds_and_leaves_the_event_unposted(): void
    {
        $this->payOnBusinessDay($this->cashierToken, '10.00');
        AccountingPeriod::factory()->closed()->create(['year' => 2030, 'month' => 8]);

        $closeout = $this->createVerifiedCloseout($this->cashierToken, []);

        $this->assertSame(CashierCloseout::STATUS_VERIFIED, $closeout->status);
        $this->assertSame(0, JournalEntry::where('source_type', JournalEntry::SOURCE_CASHIER_CLOSEOUT)->count());
        $this->fetchUnposted($this->adminToken)->assertOk()->assertJsonPath('unposted_events.0.reason', UnpostedEventFinder::REASON_PERIOD_CLOSED);
    }

    public function test_a_failed_verify_posting_leaves_the_event_unposted(): void
    {
        $this->payOnBusinessDay($this->cashierToken, '10.00');
        $this->unmapPurpose(PostingMapping::PURPOSE_CASH_SHORT_OVER);

        $closeout = $this->createVerifiedCloseout($this->cashierToken, []);

        $this->assertSame(CashierCloseout::STATUS_VERIFIED, $closeout->status);
        $event = $this->fetchUnposted($this->adminToken)->assertOk()->assertJsonPath('meta.total', 1)->json('unposted_events.0');
        $this->assertSame(self::EVENT_KEYS, array_keys($event));
        $this->assertSame([UnpostedEventFinder::TYPE_CLOSEOUT_OVER_SHORT, $closeout->id, null, '10.00', UnpostedEventFinder::REASON_MAPPING_MISSING], [$event['type'], $event['source_id'], $event['student'], $event['amount'], $event['reason']]);
    }

    public function test_post_pending_posts_the_closeout_event(): void
    {
        $this->payOnBusinessDay($this->cashierToken, '10.00');
        $this->unmapPurpose(PostingMapping::PURPOSE_CASH_SHORT_OVER);
        $closeout = $this->createVerifiedCloseout($this->cashierToken, []);
        PostingMapping::create(['purpose' => PostingMapping::PURPOSE_CASH_SHORT_OVER, 'account_id' => $this->findAccountByCode('5110')->id]);

        $this->postPending($this->adminToken)->assertOk()->assertJsonPath('posted_count', 1)->assertJsonPath('failed_count', 0);

        $entry = $this->findSourceEntry(JournalEntry::SOURCE_CASHIER_CLOSEOUT, $closeout->id);
        $this->assertSame(['5110' => ['10.00', '0.00'], '1010' => ['0.00', '10.00']], $this->mapLinesByCode($entry));
        $this->fetchUnposted($this->adminToken)->assertJsonPath('meta.total', 0);
    }

    public function test_the_closeout_entry_is_locked_and_links_to_its_source(): void
    {
        $this->payOnBusinessDay($this->cashierToken, '10.00');
        $closeout = $this->createVerifiedCloseout($this->cashierToken, []);
        $entry = $this->findSourceEntry(JournalEntry::SOURCE_CASHIER_CLOSEOUT, $closeout->id);

        $this->sendAs($this->adminToken, 'GET', self::JOURNAL_ENTRIES_URL.'/'.$entry->id)
            ->assertOk()
            ->assertJsonPath('journal_entry.source_link', ['type' => JournalEntry::SOURCE_CASHIER_CLOSEOUT, 'id' => $closeout->id])
            ->assertJsonPath('journal_entry.can_reverse', false);
        $this->sendAs($this->adminToken, 'POST', self::JOURNAL_ENTRIES_URL.'/'.$entry->id.'/reverse', ['date' => self::BUSINESS_DATE, 'reason' => 'Mistake'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.entry.0', JournalEntryController::BILLING_LOCKED_MESSAGE);
        $this->sendAs($this->adminToken, 'GET', self::JOURNAL_ENTRIES_URL.'?source=cashier_closeout')->assertOk()->assertJsonCount(1, 'journal_entries');
    }
}
