<?php

namespace Tests\Feature;

use App\Http\Controllers\JournalEntryController;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\DisbursementVoucher;
use App\Models\JournalEntry;
use App\Models\PostingMapping;
use App\Models\User;
use App\Support\UnpostedEventFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithDisbursements;
use Tests\TestCase;

class DisbursementPostingTest extends TestCase
{
    use InteractsWithDisbursements;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDisbursementFixtures();
    }

    private function createAdminActor(): int
    {
        return User::where('email', 'acting@admin.test')->firstOrFail()->id;
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return list<string>
     */
    private function listVoucherEventTypes(array $events): array
    {
        $voucherTypes = [UnpostedEventFinder::TYPE_DISBURSEMENT_VOUCHER, UnpostedEventFinder::TYPE_DISBURSEMENT_VOUCHER_VOID];

        return array_values(array_filter(array_column($events, 'type'), fn (string $type) => in_array($type, $voucherTypes, true)));
    }

    public function test_release_posts_the_lines_the_withholding_and_the_source_account(): void
    {
        $released = $this->createReleasedVoucher();

        $entry = $this->findVoucherEntry($released['id']);

        $this->assertSame(
            ['5030' => ['10000.00', '0.00'], '5050' => ['2500.00', '0.00'], '2100' => ['0.00', '200.00'], '1020' => ['0.00', '12300.00']],
            $this->mapLinesByCode($entry),
        );
        $this->assertSame([self::RELEASE_DATE, 'DV-000001', 'Disbursement DV-000001 — '.$released['payee']['name']], [$entry->entry_date->toDateString(), $entry->reference, $entry->description]);
        $this->assertSame(JournalEntry::STATUS_POSTED, $entry->status);
    }

    public function test_zero_withholding_posts_no_withholding_line(): void
    {
        $released = $this->createReleasedVoucher(['withholding_tax_amount' => null]);

        $this->assertSame(
            ['5030' => ['10000.00', '0.00'], '5050' => ['2500.00', '0.00'], '1020' => ['0.00', '12500.00']],
            $this->mapLinesByCode($this->findVoucherEntry($released['id'])),
        );
    }

    public function test_a_cash_voucher_credits_cash_on_hand(): void
    {
        $approved = $this->createApprovedVoucher(['payment_method' => 'cash']);
        $this->releaseVoucher($approved['id'], ['release_date' => self::RELEASE_DATE])->assertOk();

        $this->assertSame(['0.00', '12300.00'], $this->mapLinesByCode($this->findVoucherEntry($approved['id']))['1010']);
    }

    public function test_the_chosen_source_account_is_credited(): void
    {
        $customBank = Account::factory()->create();
        $released = $this->createReleasedVoucher(['source_account_id' => $customBank->id]);

        $linesByCode = $this->mapLinesByCode($this->findVoucherEntry($released['id']));

        $this->assertSame(['0.00', '12300.00'], $linesByCode[(string) $customBank->code]);
        $this->assertArrayNotHasKey('1020', $linesByCode);
    }

    public function test_void_posts_a_linked_reversal_dated_today_and_keeps_the_original(): void
    {
        $released = $this->createReleasedVoucher();
        $this->voidVoucher($released['id'], 'Check lost')->assertOk();

        $original = $this->findVoucherEntry($released['id']);
        $reversal = JournalEntry::where('reversal_of_id', $original->id)->firstOrFail();

        $this->assertNotNull($original->reversed_by_id);
        $this->assertSame($reversal->id, $original->reversed_by_id);
        $this->assertSame([self::TODAY, 'Check lost'], [$reversal->entry_date->toDateString(), $reversal->reversal_reason]);
        $this->assertSame(
            ['5030' => ['0.00', '10000.00'], '5050' => ['0.00', '2500.00'], '2100' => ['200.00', '0.00'], '1020' => ['12300.00', '0.00']],
            $this->mapLinesByCode($reversal),
        );
    }

    /** Defensive: unreachable through the close API (month_not_ended), kept to prove the lock. */
    public function test_release_in_a_closed_month_succeeds_and_leaves_the_event_unposted(): void
    {
        $approved = $this->createApprovedVoucher();
        AccountingPeriod::factory()->closed()->create(['year' => 2030, 'month' => 7]);

        $this->releaseVoucher($approved['id'], ['release_date' => self::RELEASE_DATE, 'check_number' => 'CHK-1001', 'check_date' => self::RELEASE_DATE])->assertOk();

        $this->assertNull($this->findVoucherEntry($approved['id']));
        $this->assertSame([[UnpostedEventFinder::TYPE_DISBURSEMENT_VOUCHER, $approved['id'], UnpostedEventFinder::REASON_PERIOD_CLOSED]], $this->listUnpostedBriefs());
    }

    /** Defensive: unreachable through the close API (month_not_ended), kept to prove the lock. */
    public function test_void_in_a_closed_month_succeeds_and_leaves_the_reversal_unposted(): void
    {
        $released = $this->createReleasedVoucher();
        AccountingPeriod::factory()->closed()->create(['year' => 2030, 'month' => 7]);

        $this->voidVoucher($released['id'])->assertOk();

        $this->assertNull($this->findVoucherEntry($released['id'])->reversed_by_id);
        $this->assertSame([[UnpostedEventFinder::TYPE_DISBURSEMENT_VOUCHER_VOID, $released['id'], UnpostedEventFinder::REASON_PERIOD_CLOSED]], $this->listUnpostedBriefs());
    }

    public function test_unmapped_withholding_leaves_an_event(): void
    {
        $this->unmapPurpose(PostingMapping::PURPOSE_WITHHOLDING_TAX_PAYABLE);
        $released = $this->createReleasedVoucher();

        $this->assertNull($this->findVoucherEntry($released['id']));
        $events = $this->fetchUnposted($this->adminToken)->assertOk()->json('unposted_events');
        $event = collect($events)->firstWhere('type', UnpostedEventFinder::TYPE_DISBURSEMENT_VOUCHER);
        $this->assertSame(
            [$released['id'], null, '12500.00', UnpostedEventFinder::REASON_MAPPING_MISSING, self::RELEASE_DATE],
            [$event['source_id'], $event['student'], $event['amount'], $event['reason'], $event['date']],
        );

        PostingMapping::create(['purpose' => PostingMapping::PURPOSE_WITHHOLDING_TAX_PAYABLE, 'account_id' => $this->findAccountByCode('2100')->id]);
        $this->postPending($this->adminToken)->assertOk()->assertJsonPath('failed_count', 0)->assertJsonPath('posted_count', 1);

        $this->assertNotNull($this->findVoucherEntry($released['id']));
    }

    public function test_inactive_line_account_leaves_an_event(): void
    {
        $approved = $this->createApprovedVoucher();
        $this->deactivateSeeded('5030');
        $this->releaseVoucher($approved['id'], ['release_date' => self::RELEASE_DATE, 'check_number' => 'CHK-1', 'check_date' => self::RELEASE_DATE])->assertOk();

        $this->assertNull($this->findVoucherEntry($approved['id']));
        $events = $this->fetchUnposted($this->adminToken)->assertOk()->json('unposted_events');
        $this->assertSame(UnpostedEventFinder::REASON_ACCOUNT_INACTIVE, collect($events)->firstWhere('type', UnpostedEventFinder::TYPE_DISBURSEMENT_VOUCHER)['reason']);

        $this->findAccountByCode('5030')->forceFill(['is_active' => true])->save();
        $this->postPending($this->adminToken)->assertOk()->assertJsonPath('posted_count', 1);

        $this->assertNotNull($this->findVoucherEntry($approved['id']));
    }

    public function test_failed_reversal_leaves_a_void_event(): void
    {
        $released = $this->createReleasedVoucher();
        // the void as it stands when the reversal failed: the voucher is voided and its original entry is still unreversed
        DisbursementVoucher::findOrFail($released['id'])->forceFill(['status' => DisbursementVoucher::STATUS_VOIDED, 'voided_at' => now(), 'voided_by' => $this->createAdminActor(), 'void_reason' => 'Direct void'])->save();

        $this->assertNull($this->findVoucherEntry($released['id'])->reversed_by_id);
        $events = $this->fetchUnposted($this->adminToken)->assertOk()->json('unposted_events');
        $voidEvent = collect($events)->firstWhere('type', UnpostedEventFinder::TYPE_DISBURSEMENT_VOUCHER_VOID);
        $this->assertSame([$released['id'], '12500.00', UnpostedEventFinder::REASON_NOT_POSTED, null], [$voidEvent['source_id'], $voidEvent['amount'], $voidEvent['reason'], $voidEvent['student']]);
        $this->assertSame([UnpostedEventFinder::TYPE_DISBURSEMENT_VOUCHER_VOID], $this->listVoucherEventTypes($events));

        $this->postPending($this->adminToken)->assertOk()->assertJsonPath('posted_count', 1);

        $this->assertNotNull($this->findVoucherEntry($released['id'])->reversed_by_id);
    }

    public function test_voided_unposted_voucher_leaves_no_event(): void
    {
        $this->unmapPurpose(PostingMapping::PURPOSE_WITHHOLDING_TAX_PAYABLE);
        $released = $this->createReleasedVoucher();
        $this->voidVoucher($released['id'])->assertOk();

        $events = $this->fetchUnposted($this->adminToken)->assertOk()->json('unposted_events');

        $this->assertSame([], $this->listVoucherEventTypes($events));
        $this->assertNull($this->findVoucherEntry($released['id']));
    }

    public function test_voucher_entries_are_locked(): void
    {
        $released = $this->createReleasedVoucher();
        $entry = $this->findVoucherEntry($released['id']);

        $this->sendAs($this->adminToken, 'GET', self::JOURNAL_ENTRIES_URL.'/'.$entry->id)
            ->assertOk()
            ->assertJsonPath('journal_entry.source_link', ['type' => 'disbursement_voucher', 'id' => $released['id']])
            ->assertJsonPath('journal_entry.can_reverse', false);
        $this->sendAs($this->adminToken, 'DELETE', self::JOURNAL_ENTRIES_URL.'/'.$entry->id)
            ->assertUnprocessable()
            ->assertJsonPath('errors.entry.0', JournalEntryController::BILLING_LOCKED_MESSAGE);
        $this->sendAs($this->adminToken, 'POST', self::JOURNAL_ENTRIES_URL.'/'.$entry->id.'/reverse', ['reversal_reason' => 'Manual', 'entry_date' => self::TODAY])
            ->assertUnprocessable();
    }

    public function test_the_journal_list_filters_by_the_voucher_source(): void
    {
        $this->createReleasedVoucher();

        $this->sendAs($this->adminToken, 'GET', self::JOURNAL_ENTRIES_URL.'?source=disbursement_voucher')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('journal_entries.0.source', 'disbursement_voucher');
    }

    public function test_posting_settings_lists_withholding_taxes_payable_sixteenth(): void
    {
        $mappingRows = $this->sendAs($this->adminToken, 'GET', self::POSTING_SETTINGS_URL)->assertOk()->json('posting_mappings');

        $this->assertCount(17, $mappingRows);
        $this->assertSame('withholding_tax_payable', $mappingRows[15]['purpose']);
        $this->assertSame(['Withholding taxes payable', 'cash', 'liability', '2100'], [$mappingRows[15]['label'], $mappingRows[15]['group'], $mappingRows[15]['account_type'], $mappingRows[15]['account']['code']]);
    }
}
