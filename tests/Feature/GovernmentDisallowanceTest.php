<?php

namespace Tests\Feature;

use App\Http\Controllers\GovernmentClaimLineController;
use App\Http\Controllers\JournalEntryController;
use App\Models\AccountingPeriod;
use App\Models\GovernmentClaim;
use App\Models\GovernmentClaimLine;
use App\Models\JournalEntry;
use App\Models\PostingMapping;
use App\Support\AccountBalanceCalculator;
use App\Support\UnpostedEventFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithGovernmentClaims;
use Tests\TestCase;

class GovernmentDisallowanceTest extends TestCase
{
    use InteractsWithGovernmentClaims;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpGovernmentFixtures();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideBadReasons(): array
    {
        return ['missing reason' => ['missing reason'], 'long reason' => ['long reason']];
    }

    /** @param  array<string, mixed>  $claim */
    private function firstLineId(array $claim): int
    {
        return $claim['lines'][0]['id'];
    }

    public function test_disallow_posts_the_expense_against_the_government_receivable(): void
    {
        $claim = $this->createSubmittedClaim();
        $lineId = $this->firstLineId($claim);

        $response = $this->disallowLine($lineId, 'Not enrolled')->assertOk();

        $detail = $response->json('government_claim');
        $this->assertSame(self::CLAIM_KEYS, array_keys($detail));
        $this->assertSame(['disallowed', 'Not enrolled', false, true], [$detail['lines'][0]['status'], $detail['lines'][0]['disallow_reason'], $detail['lines'][0]['can_disallow'], $detail['lines'][0]['can_undo_disallowance']]);
        $this->assertNotNull($detail['lines'][0]['disallowed_at']);
        $this->assertSame(['9000.00', '9000.00', 'submitted'], [$detail['disallowed_total'], $detail['open_total'], $detail['status']]);
        $entry = $this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_DISALLOWANCE, $lineId);
        $this->assertSame(['5120' => ['9000.00', '0.00'], '1110' => ['0.00', '9000.00']], $this->mapLinesByCode($entry));
        $student = GovernmentClaimLine::findOrFail($lineId)->student;
        $this->assertSame(['GC-000001', self::CLAIM_DATE, 'Government disallowance GC-000001 — '.$student->first_name.' '.$student->last_name], [$entry->reference, $entry->entry_date->toDateString(), $entry->description]);
    }

    public function test_disallowing_the_last_open_line_settles_the_claim(): void
    {
        $claim = $this->createSubmittedClaim(1);

        $detail = $this->disallowLine($this->firstLineId($claim))->assertOk()->json('government_claim');

        $this->assertSame(['settled', '0.00'], [$detail['status'], $detail['open_total']]);
        $this->assertNotNull($detail['settled_at']);
    }

    public function test_draft_claim_or_paid_line_cannot_be_disallowed(): void
    {
        $student = $this->assessGrantee($this->escType);
        $draft = $this->createClaim([$student->id]);
        $this->disallowLine($this->firstLineId($draft))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['line' => GovernmentClaimLineController::NOT_DISALLOWABLE_MESSAGE]);

        $submitted = $this->createSubmittedClaim(1);
        $this->recordCollection($submitted['id'], ['amount' => '9000.00', 'line_ids' => [$this->firstLineId($submitted)]])->assertCreated();
        $this->disallowLine($this->firstLineId($submitted))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['line' => GovernmentClaimLineController::NOT_DISALLOWABLE_MESSAGE]);

        $this->assertSame(0, JournalEntry::where('source_type', JournalEntry::SOURCE_GOVERNMENT_DISALLOWANCE)->count());
    }

    public function test_undo_posts_a_linked_reversal_and_reopens_the_line_and_claim(): void
    {
        $claim = $this->createSubmittedClaim(1);
        $lineId = $this->firstLineId($claim);
        $this->disallowLine($lineId)->assertOk();

        $detail = $this->undoDisallowance($lineId, 'Resolved with DepEd')->assertOk()->json('government_claim');

        $this->assertSame(['open', 'Resolved with DepEd', true, 'submitted'], [$detail['lines'][0]['status'], $detail['lines'][0]['disallow_undo_reason'], $detail['lines'][0]['can_disallow'], $detail['status']]);
        $this->assertNull($detail['settled_at']);
        $original = $this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_DISALLOWANCE, $lineId);
        $reversal = JournalEntry::where('reversal_of_id', $original->id)->firstOrFail();
        $this->assertSame($reversal->id, $original->refresh()->reversed_by_id);
        $this->assertSame(['5120' => ['0.00', '9000.00'], '1110' => ['9000.00', '0.00']], $this->mapLinesByCode($reversal));
        $this->assertSame('Resolved with DepEd', $reversal->reversal_reason);
    }

    public function test_undoing_an_open_line_is_refused(): void
    {
        $claim = $this->createSubmittedClaim(1);

        $this->undoDisallowance($this->firstLineId($claim))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['line' => GovernmentClaimLineController::NOT_DISALLOWED_MESSAGE]);

        $this->assertSame(0, JournalEntry::where('source_type', JournalEntry::SOURCE_GOVERNMENT_DISALLOWANCE)->count());
    }

    public function test_redisallow_after_undo_posts_a_new_entry(): void
    {
        $claim = $this->createSubmittedClaim(1);
        $lineId = $this->firstLineId($claim);

        $this->disallowLine($lineId)->assertOk();
        $this->undoDisallowance($lineId)->assertOk();
        $detail = $this->disallowLine($lineId, 'Second round')->assertOk()->json('government_claim');

        $this->assertSame(['disallowed', 'Second round', null], [$detail['lines'][0]['status'], $detail['lines'][0]['disallow_reason'], $detail['lines'][0]['disallow_undo_reason']]);
        $entries = JournalEntry::where('source_type', JournalEntry::SOURCE_GOVERNMENT_DISALLOWANCE)->where('source_id', $lineId)->orderBy('id')->get();
        $this->assertCount(3, $entries);
        $this->assertSame([false, true, false], $entries->map(fn (JournalEntry $entry) => $entry->isReversal())->all());
        $this->assertSame([true, false, false], $entries->map(fn (JournalEntry $entry) => $entry->isReversed())->all());
        $disallowanceAccount = $this->findAccountByCode('5120');
        $this->assertSame('9000.00', AccountBalanceCalculator::formatAmount(AccountBalanceCalculator::calculateBalanceAsOf($disallowanceAccount, self::CLAIM_DATE)));
    }

    public function test_unmapped_disallowance_purpose_leaves_an_event(): void
    {
        $claim = $this->createSubmittedClaim(1);
        $lineId = $this->firstLineId($claim);
        $this->unmapPurpose(PostingMapping::PURPOSE_GOVERNMENT_DISALLOWANCE);

        $this->disallowLine($lineId)->assertOk();

        $this->assertNull($this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_DISALLOWANCE, $lineId));
        $event = collect($this->fetchUnposted($this->adminToken)->assertOk()->json('unposted_events'))->firstWhere('type', UnpostedEventFinder::TYPE_GOVERNMENT_DISALLOWANCE);
        $this->assertSame([$lineId, '9000.00', UnpostedEventFinder::REASON_MAPPING_MISSING, $claim['lines'][0]['student']], [$event['source_id'], $event['amount'], $event['reason'], $event['student']]);

        PostingMapping::create(['purpose' => PostingMapping::PURPOSE_GOVERNMENT_DISALLOWANCE, 'account_id' => $this->findAccountByCode('5120')->id]);
        $this->postPending($this->adminToken)->assertOk()->assertJsonPath('failed_count', 0)->assertJsonPath('posted_count', 1);

        $this->assertNotNull($this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_DISALLOWANCE, $lineId));
    }

    public function test_open_line_with_an_unreversed_original_is_listed_as_an_undo_and_reversed(): void
    {
        $claim = $this->createSubmittedClaim(1);
        $lineId = $this->firstLineId($claim);
        $this->disallowLine($lineId)->assertOk();
        GovernmentClaimLine::findOrFail($lineId)->forceFill([
            'status' => GovernmentClaimLine::STATUS_OPEN,
            'disallow_undone_at' => now(),
            'disallow_undone_by' => GovernmentClaim::firstOrFail()->created_by,
            'disallow_undo_reason' => 'Direct undo',
        ])->save();

        $events = $this->fetchUnposted($this->adminToken)->assertOk()->json('unposted_events');
        $this->assertSame([UnpostedEventFinder::TYPE_GOVERNMENT_DISALLOWANCE_UNDO, $lineId, '9000.00', UnpostedEventFinder::REASON_NOT_POSTED], [$events[0]['type'], $events[0]['source_id'], $events[0]['amount'], $events[0]['reason']]);

        $this->postPending($this->adminToken)->assertOk()->assertJsonPath('posted_count', 1);

        $this->assertNotNull($this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_DISALLOWANCE, $lineId)->reversed_by_id);
        $this->assertSame([], $this->fetchUnposted($this->adminToken)->json('unposted_events'));
    }

    /** Defensive: unreachable through the close API (month_not_ended), kept to prove the lock. */
    public function test_disallow_in_a_closed_month_succeeds_and_leaves_the_event_unposted(): void
    {
        $claim = $this->createSubmittedClaim();
        $lineId = $this->firstLineId($claim);
        AccountingPeriod::factory()->closed()->create(['year' => 2030, 'month' => 7]);

        $this->disallowLine($lineId)->assertOk();

        $this->assertNull($this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_DISALLOWANCE, $lineId));
        $this->assertSame([[UnpostedEventFinder::TYPE_GOVERNMENT_DISALLOWANCE, $lineId, UnpostedEventFinder::REASON_PERIOD_CLOSED]], $this->listUnpostedBriefs());
    }

    /** Defensive: unreachable through the close API (month_not_ended), kept to prove the lock. */
    public function test_undo_in_a_closed_month_succeeds_and_leaves_the_reversal_unposted(): void
    {
        $claim = $this->createSubmittedClaim(1);
        $lineId = $this->firstLineId($claim);
        $this->disallowLine($lineId)->assertOk();
        AccountingPeriod::factory()->closed()->create(['year' => 2030, 'month' => 7]);

        $this->undoDisallowance($lineId)->assertOk();

        $this->assertNull($this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_DISALLOWANCE, $lineId)->reversed_by_id);
        $this->assertSame([[UnpostedEventFinder::TYPE_GOVERNMENT_DISALLOWANCE_UNDO, $lineId, UnpostedEventFinder::REASON_PERIOD_CLOSED]], $this->listUnpostedBriefs());
    }

    public function test_disallowance_entry_is_locked_and_links_to_its_claim(): void
    {
        $claim = $this->createSubmittedClaim(1);
        $lineId = $this->firstLineId($claim);
        $this->disallowLine($lineId)->assertOk();
        $entry = $this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_DISALLOWANCE, $lineId);

        $this->sendAs($this->adminToken, 'GET', self::JOURNAL_ENTRIES_URL.'/'.$entry->id)
            ->assertOk()
            ->assertJsonPath('journal_entry.source_link', ['type' => 'government_claim', 'id' => $claim['id']])
            ->assertJsonPath('journal_entry.can_reverse', false);
        $this->sendAs($this->adminToken, 'POST', self::JOURNAL_ENTRIES_URL.'/'.$entry->id.'/reverse', ['reason' => 'Manual'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.entry.0', JournalEntryController::BILLING_LOCKED_MESSAGE);
    }

    public function test_unknown_line_returns_404(): void
    {
        $this->disallowLine(self::MISSING_ID)->assertNotFound();
        $this->undoDisallowance(self::MISSING_ID)->assertNotFound();
    }

    #[DataProvider('provideBadReasons')]
    public function test_disallow_rejects_bad_input(string $case): void
    {
        $claim = $this->createSubmittedClaim(1);
        $payload = $case === 'missing reason' ? [] : ['reason' => str_repeat('a', 501)];

        $this->sendAs($this->adminToken, 'PUT', self::CLAIM_LINES_URL.'/'.$this->firstLineId($claim).'/disallow', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);

        $this->assertSame(GovernmentClaimLine::STATUS_OPEN, GovernmentClaimLine::firstOrFail()->status);
    }
}
