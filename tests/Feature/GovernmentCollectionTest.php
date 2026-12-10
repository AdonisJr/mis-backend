<?php

namespace Tests\Feature;

use App\Http\Controllers\GovernmentCollectionController;
use App\Http\Controllers\JournalEntryController;
use App\Http\Requests\StoreBankDepositRequest;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\GovernmentClaim;
use App\Models\GovernmentClaimLine;
use App\Models\GovernmentCollection;
use App\Models\JournalEntry;
use App\Models\PostingMapping;
use App\Support\JournalPosting;
use App\Support\UnpostedEventFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithGovernmentClaims;
use Tests\TestCase;

class GovernmentCollectionTest extends TestCase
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
    public static function provideBadInput(): array
    {
        return [
            'zero amount' => ['zero amount'],
            'three decimal amount' => ['three decimal amount'],
            'missing reference' => ['missing reference'],
            'empty line ids' => ['empty line ids'],
            'tomorrow date' => ['tomorrow date'],
            'inactive bank' => ['inactive bank'],
            'non asset bank' => ['non asset bank'],
        ];
    }

    /**
     * @param  array<string, mixed>  $claim
     * @return list<int>
     */
    private function listLineIds(array $claim): array
    {
        return array_column($claim['lines'], 'id');
    }

    public function test_collection_posts_the_bank_against_the_government_receivable(): void
    {
        $claim = $this->createSubmittedClaim();
        $lineIds = $this->listLineIds($claim);

        $response = $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => [$lineIds[0]], 'remarks' => 'LBP credit memo'])->assertCreated();

        $detail = $response->json('government_claim');
        $collection = GovernmentCollection::firstOrFail();
        $this->assertSame(self::CLAIM_KEYS, array_keys($detail));
        $this->assertSame(self::COLLECTION_KEYS, array_keys($detail['collections'][0]));
        $this->assertSame([['claim_line_id' => $lineIds[0], 'amount' => '9000.00']], $detail['collections'][0]['lines']);
        $this->assertSame(['paid', 'open'], array_column($detail['lines'], 'status'));
        $this->assertSame(['18000.00', '9000.00', '0.00', '9000.00', 'submitted'], [$detail['claimed_total'], $detail['collected_total'], $detail['disallowed_total'], $detail['open_total'], $detail['status']]);
        $this->assertSame(['valid', '1020', true], [$detail['collections'][0]['status'], $detail['collections'][0]['bank_account']['code'], $detail['collections'][0]['can_void']]);
        $entry = $this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_COLLECTION, $collection->id);
        $this->assertSame(['1020' => ['9000.00', '0.00'], '1110' => ['0.00', '9000.00']], $this->mapLinesByCode($entry));
        $this->assertSame(['LBP-0001', self::CLAIM_DATE, 'Government collection GC-000001 — LBP-0001'], [$entry->reference, $entry->entry_date->toDateString(), $entry->description]);
    }

    public function test_collection_posts_to_a_chosen_bank_account(): void
    {
        $claim = $this->createSubmittedClaim(1);
        $customBank = Account::factory()->create();

        $response = $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => $this->listLineIds($claim), 'bank_account_id' => $customBank->id])->assertCreated();

        $response->assertJsonPath('government_claim.collections.0.bank_account.id', $customBank->id);
        $entry = $this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_COLLECTION, GovernmentCollection::firstOrFail()->id);
        $this->assertSame([(string) $customBank->code, '1110'], array_map('strval', array_keys($this->mapLinesByCode($entry))));
    }

    public function test_collection_above_the_open_total_is_refused(): void
    {
        $claim = $this->createSubmittedClaim();

        $this->recordCollection($claim['id'], ['amount' => '18000.01', 'line_ids' => $this->listLineIds($claim)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount' => sprintf(GovernmentCollectionController::OVER_CAP_MESSAGE_FORMAT, '18000.00')]);

        $this->assertSame(0, GovernmentCollection::count());
    }

    public function test_collection_amount_must_equal_the_picked_lines(): void
    {
        $claim = $this->createSubmittedClaim();

        $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => $this->listLineIds($claim)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount' => sprintf(GovernmentCollectionController::AMOUNT_MISMATCH_MESSAGE_FORMAT, '18000.00')]);
        $this->recordCollection($claim['id'], ['amount' => '4500.00', 'line_ids' => [$this->listLineIds($claim)[0]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount' => sprintf(GovernmentCollectionController::AMOUNT_MISMATCH_MESSAGE_FORMAT, '9000.00')]);
    }

    public function test_collection_rejects_lines_that_are_not_open(): void
    {
        $claim = $this->createSubmittedClaim();
        $otherClaim = $this->createSubmittedClaim(1);
        $lineIds = $this->listLineIds($claim);
        $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => [$lineIds[0]]])->assertCreated();

        $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => [$lineIds[0]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['line_ids.0' => GovernmentCollectionController::LINE_NOT_OPEN_MESSAGE]);
        $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => [$this->listLineIds($otherClaim)[0]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['line_ids.0' => GovernmentCollectionController::LINE_NOT_OPEN_MESSAGE]);
        $this->assertSame(1, GovernmentCollection::count());
    }

    public function test_collection_on_a_draft_claim_is_refused(): void
    {
        $student = $this->assessGrantee($this->escType);
        $claim = $this->createClaim([$student->id]);

        $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => $this->listLineIds($claim)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => GovernmentCollectionController::NOT_SUBMITTED_MESSAGE]);
    }

    public function test_last_line_paid_settles_the_claim_and_void_reopens_it(): void
    {
        $claim = $this->createSubmittedClaim();
        $lineIds = $this->listLineIds($claim);
        $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => [$lineIds[0]]])->assertCreated();

        $settled = $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => [$lineIds[1]], 'reference_no' => 'LBP-0002'])->assertCreated()->json('government_claim');

        $this->assertSame(['settled', ['paid', 'paid'], '0.00'], [$settled['status'], array_column($settled['lines'], 'status'), $settled['open_total']]);
        $this->assertNotNull($settled['settled_at']);
        $this->assertSame([false, false], [$settled['can_record_collection'], $settled['can_disallow_lines']]);
        $newestCollection = $settled['collections'][0];
        $this->assertSame('LBP-0002', $newestCollection['reference_no']);

        $reopened = $this->voidCollection($newestCollection['id'])->assertOk()->json('government_claim');

        $this->assertSame(['submitted', ['paid', 'open'], '9000.00', '9000.00'], [$reopened['status'], array_column($reopened['lines'], 'status'), $reopened['collected_total'], $reopened['open_total']]);
        $this->assertNull($reopened['settled_at']);
        $this->assertSame(['voided', 'Wrong remittance', false], [$reopened['collections'][0]['status'], $reopened['collections'][0]['void_reason'], $reopened['collections'][0]['can_void']]);
        $original = $this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_COLLECTION, $newestCollection['id']);
        $reversal = JournalEntry::where('reversal_of_id', $original->id)->firstOrFail();
        $this->assertSame($reversal->id, $original->refresh()->reversed_by_id);
        $this->assertSame(['1020' => ['0.00', '9000.00'], '1110' => ['9000.00', '0.00']], $this->mapLinesByCode($reversal));
        $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => [$lineIds[1]], 'reference_no' => 'LBP-0003'])->assertCreated();
    }

    public function test_voiding_twice_is_refused(): void
    {
        $claim = $this->createSubmittedClaim(1);
        $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => $this->listLineIds($claim)])->assertCreated();
        $collectionId = GovernmentCollection::firstOrFail()->id;
        $this->voidCollection($collectionId)->assertOk();

        $this->voidCollection($collectionId)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['government_collection' => GovernmentCollectionController::ALREADY_VOIDED_MESSAGE]);

        $this->assertSame(1, JournalEntry::whereNotNull('reversal_of_id')->where('source_type', JournalEntry::SOURCE_GOVERNMENT_COLLECTION)->count());
        $this->sendAs($this->adminToken, 'PUT', self::COLLECTIONS_URL.'/'.self::MISSING_ID.'/void', ['void_reason' => 'x'])->assertNotFound();
        $this->sendAs($this->adminToken, 'PUT', self::COLLECTIONS_URL.'/'.$collectionId.'/void', [])->assertUnprocessable()->assertJsonValidationErrors(['void_reason']);
    }

    public function test_collection_date_edges(): void
    {
        $claim = $this->createSubmittedClaim();
        $lineIds = $this->listLineIds($claim);

        $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => [$lineIds[0]], 'collection_date' => '2030-07-14'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['collection_date' => GovernmentCollectionController::DATE_BEFORE_SUBMIT_MESSAGE]);
        $this->assertSame(0, GovernmentCollection::count());

        $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => [$lineIds[0]], 'collection_date' => self::CLAIM_DATE])->assertCreated();
    }

    public function test_unmapped_receivable_leaves_a_government_collection_event(): void
    {
        $claim = $this->createSubmittedClaim(1);
        $this->unmapPurpose(PostingMapping::PURPOSE_RECEIVABLE_GOVERNMENT);

        $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => $this->listLineIds($claim)])->assertCreated();

        $collection = GovernmentCollection::firstOrFail();
        $this->assertNull($this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_COLLECTION, $collection->id));
        $events = $this->fetchUnposted($this->adminToken)->assertOk()->json('unposted_events');
        $event = collect($events)->firstWhere('type', UnpostedEventFinder::TYPE_GOVERNMENT_COLLECTION);
        $this->assertSame([$collection->id, null, '9000.00', UnpostedEventFinder::REASON_MAPPING_MISSING, self::CLAIM_DATE], [$event['source_id'], $event['student'], $event['amount'], $event['reason'], $event['date']]);

        PostingMapping::create(['purpose' => PostingMapping::PURPOSE_RECEIVABLE_GOVERNMENT, 'account_id' => $this->findAccountByCode('1110')->id]);
        $this->postPending($this->adminToken)->assertOk()->assertJsonPath('failed_count', 0);

        $this->assertNotNull($this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_COLLECTION, $collection->id));
    }

    public function test_voided_collection_with_an_unreversed_original_is_listed_and_reversed(): void
    {
        $claim = $this->createSubmittedClaim(1);
        $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => $this->listLineIds($claim)])->assertCreated();
        $collection = GovernmentCollection::firstOrFail();
        $collection->forceFill(['voided_at' => now(), 'voided_by' => $collection->recorded_by, 'void_reason' => 'Direct void'])->save();
        $collection->lines()->each(fn (GovernmentClaimLine $line) => $line->forceFill(['status' => GovernmentClaimLine::STATUS_OPEN])->save());

        $events = $this->fetchUnposted($this->adminToken)->assertOk()->json('unposted_events');
        $this->assertSame([UnpostedEventFinder::TYPE_GOVERNMENT_COLLECTION_VOID, $collection->id, '9000.00', UnpostedEventFinder::REASON_NOT_POSTED], [$events[0]['type'], $events[0]['source_id'], $events[0]['amount'], $events[0]['reason']]);

        $this->postPending($this->adminToken)->assertOk()->assertJsonPath('posted_count', 1);

        $this->assertNotNull($this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_COLLECTION, $collection->id)->reversed_by_id);
        $this->assertSame([], $this->fetchUnposted($this->adminToken)->json('unposted_events'));
    }

    /** Defensive: unreachable through the close API (month_not_ended), kept to prove the lock. */
    public function test_collection_in_a_closed_month_succeeds_and_leaves_the_event_unposted(): void
    {
        $claim = $this->createSubmittedClaim(1);
        AccountingPeriod::factory()->closed()->create(['year' => 2030, 'month' => 7]);

        $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => $this->listLineIds($claim)])->assertCreated();

        $collection = GovernmentCollection::firstOrFail();
        $this->assertNull($this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_COLLECTION, $collection->id));
        $this->assertSame([[UnpostedEventFinder::TYPE_GOVERNMENT_COLLECTION, $collection->id, UnpostedEventFinder::REASON_PERIOD_CLOSED]], $this->listUnpostedBriefs());
    }

    /** Defensive: unreachable through the close API (month_not_ended), kept to prove the lock. */
    public function test_void_in_a_closed_month_succeeds_and_leaves_the_reversal_unposted(): void
    {
        $claim = $this->createSubmittedClaim(1);
        $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => $this->listLineIds($claim)])->assertCreated();
        $collection = GovernmentCollection::firstOrFail();
        AccountingPeriod::factory()->closed()->create(['year' => 2030, 'month' => 7]);

        $this->voidCollection($collection->id)->assertOk();

        $this->assertNull($this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_COLLECTION, $collection->id)->reversed_by_id);
        $this->assertSame([[UnpostedEventFinder::TYPE_GOVERNMENT_COLLECTION_VOID, $collection->id, UnpostedEventFinder::REASON_PERIOD_CLOSED]], $this->listUnpostedBriefs());
    }

    public function test_collection_entries_are_locked_and_link_to_their_claim(): void
    {
        $claim = $this->createSubmittedClaim(1);
        $this->recordCollection($claim['id'], ['amount' => '9000.00', 'line_ids' => $this->listLineIds($claim)])->assertCreated();
        $entry = $this->findSourceEntry(JournalEntry::SOURCE_GOVERNMENT_COLLECTION, GovernmentCollection::firstOrFail()->id);

        $this->sendAs($this->adminToken, 'GET', self::JOURNAL_ENTRIES_URL.'/'.$entry->id)
            ->assertOk()
            ->assertJsonPath('journal_entry.source_link', ['type' => 'government_claim', 'id' => $claim['id']])
            ->assertJsonPath('journal_entry.can_reverse', false);
        $this->sendAs($this->adminToken, 'DELETE', self::JOURNAL_ENTRIES_URL.'/'.$entry->id)
            ->assertUnprocessable()
            ->assertJsonPath('errors.entry.0', JournalEntryController::BILLING_LOCKED_MESSAGE);
        $this->sendAs($this->adminToken, 'GET', self::JOURNAL_ENTRIES_URL.'?source=government_collection')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_a_collection_has_no_edit_or_delete_route(): void
    {
        $this->sendAs($this->adminToken, 'PUT', self::COLLECTIONS_URL.'/1', ['amount' => '1.00'])->assertNotFound();
        $this->sendAs($this->adminToken, 'DELETE', self::COLLECTIONS_URL.'/1')->assertNotFound();
        $this->sendAs($this->adminToken, 'GET', self::COLLECTIONS_URL.'/1')->assertNotFound();
    }

    #[DataProvider('provideBadInput')]
    public function test_collection_rejects_bad_input(string $case): void
    {
        $claim = $this->createSubmittedClaim(1);
        $inactiveBank = Account::factory()->create(['is_active' => false]);
        $liabilityBank = Account::factory()->create(['type' => Account::TYPE_LIABILITY, 'subtype' => Account::SUBTYPE_CURRENT_LIABILITY]);
        $fields = ['amount' => '9000.00', 'line_ids' => $this->listLineIds($claim)];

        [$overrides, $errorKey] = match ($case) {
            'zero amount' => [['amount' => '0'], 'amount'],
            'three decimal amount' => [['amount' => '9000.005'], 'amount'],
            'missing reference' => [['reference_no' => null], 'reference_no'],
            'empty line ids' => [['line_ids' => []], 'line_ids'],
            'tomorrow date' => [['collection_date' => '2030-07-16'], 'collection_date'],
            'inactive bank' => [['bank_account_id' => $inactiveBank->id], 'bank_account_id'],
            'non asset bank' => [['bank_account_id' => $liabilityBank->id], 'bank_account_id'],
        };

        $response = $this->recordCollection($claim['id'], [...$fields, ...$overrides])->assertUnprocessable()->assertJsonValidationErrors([$errorKey]);

        $this->assertSame(0, GovernmentCollection::count());
        $this->assertSame(GovernmentClaim::STATUS_SUBMITTED, GovernmentClaim::firstOrFail()->status);
        $expectedMessage = match ($case) {
            'inactive bank' => JournalPosting::ACCOUNT_INACTIVE_MESSAGE,
            'non asset bank' => StoreBankDepositRequest::BANK_ACCOUNT_TYPE_MESSAGE,
            default => null,
        };
        $this->assertTrue($expectedMessage === null || in_array($expectedMessage, $response->json('errors.bank_account_id'), true));
    }
}
