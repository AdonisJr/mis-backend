<?php

namespace Tests\Feature;

use App\Http\Controllers\BankDepositController;
use App\Http\Controllers\JournalEntryController;
use App\Http\Requests\StoreBankDepositRequest;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\BankDeposit;
use App\Models\CashierCloseout;
use App\Models\JournalEntry;
use App\Models\PostingMapping;
use App\Models\User;
use App\Support\DepositNumberAllocator;
use App\Support\UnpostedEventFinder;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Concerns\InteractsWithCloseouts;
use Tests\TestCase;

class BankDepositTest extends TestCase
{
    use InteractsWithCloseouts;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAssessmentFixtures();
        $this->freezeBusinessDay();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideBadInput(): array
    {
        return [
            'empty closeouts' => ['empty closeouts'],
            'duplicate closeout id' => ['duplicate closeout id'],
            'cash and check both zero' => ['cash and check both zero'],
            'negative cash' => ['negative cash'],
            'negative check' => ['negative check'],
            'three decimal cash' => ['three decimal cash'],
            'future deposit date' => ['future deposit date'],
            'missing slip' => ['missing slip'],
            'inactive bank' => ['inactive bank'],
            'non asset bank' => ['non asset bank'],
            'missing closeout id' => ['missing closeout id'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideSplits(): array
    {
        return [
            'cash only' => ['500.00', '0.00'],
            'check only' => ['0.00', '300.00'],
            'mixed' => ['500.00', '300.00'],
        ];
    }

    public function test_deposit_posts_the_bank_against_cash_on_hand_with_a_ds_number(): void
    {
        $closeout = $this->makeCloseout('1000.00');

        $response = $this->createDeposit([$this->buildLine($closeout, '600.00')], ['remarks' => 'Morning run'])->assertCreated();

        $deposit = BankDeposit::firstOrFail();
        $this->assertSame(self::DEPOSIT_KEYS, array_keys($response->json('bank_deposit')));
        $response->assertJsonPath('bank_deposit.deposit_number', 'DS-000001')->assertJsonPath('bank_deposit.amount', '600.00')->assertJsonPath('bank_deposit.status', 'valid');
        $entry = $this->findSourceEntry(JournalEntry::SOURCE_BANK_DEPOSIT, $deposit->id);
        $this->assertSame(['1020' => ['600.00', '0.00'], '1010' => ['0.00', '600.00']], $this->mapLinesByCode($entry));
        $this->assertSame(['DS-000001', self::BUSINESS_DATE, 'Bank deposit DS-000001 — slip SLIP-1'], [$entry->reference, $entry->entry_date->toDateString(), $entry->description]);
        $this->assertSame('400.00', $this->fetchCloseoutDetail($closeout)->json('cashier_closeout.remaining_amount'));
    }

    public function test_bank_account_defaults_to_the_cash_in_bank_mapping_and_can_be_overridden(): void
    {
        $closeout = $this->makeCloseout('1000.00');
        $customBank = Account::factory()->create();

        $this->createDeposit([$this->buildLine($closeout, '100.00')])->assertCreated()->assertJsonPath('bank_deposit.bank_account.code', '1020');
        $response = $this->createDeposit([$this->buildLine($closeout, '100.00')], ['bank_account_id' => $customBank->id])->assertCreated();

        $entry = $this->findSourceEntry(JournalEntry::SOURCE_BANK_DEPOSIT, $response->json('bank_deposit.id'));
        $this->assertSame([(string) $customBank->code, '1010'], array_map('strval', array_keys($this->mapLinesByCode($entry))));
    }

    public function test_cap_refuses_an_amount_above_the_undeposited_balance(): void
    {
        $closeout = $this->makeCloseout('1000.00');

        $this->createDeposit([$this->buildLine($closeout, '1000.01')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['closeouts.0.amount' => sprintf(BankDepositController::OVER_CAP_MESSAGE_FORMAT, '1000.00')]);

        $this->assertSame(0, BankDeposit::count());
    }

    public function test_partial_deposits_reach_the_cap_and_leave_the_undeposited_list(): void
    {
        $closeout = $this->makeCloseout('1000.00');

        $this->createDeposit([$this->buildLine($closeout, '600.00')])->assertCreated();
        $this->assertSame([$closeout->id], array_column($this->fetchUndeposited()->json('undeposited_closeouts'), 'id'));
        $this->createDeposit([$this->buildLine($closeout, '400.00')])->assertCreated()->assertJsonPath('bank_deposit.deposit_number', 'DS-000002');

        $this->assertTrue($closeout->refresh()->is_fully_deposited);
        $this->assertSame([], $this->fetchUndeposited()->json('undeposited_closeouts'));
        $this->createDeposit([$this->buildLine($closeout, '0.01')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['closeouts.0.amount' => sprintf(BankDepositController::OVER_CAP_MESSAGE_FORMAT, '0.00')]);
    }

    public function test_void_reverses_the_entry_and_frees_the_amount(): void
    {
        $closeout = $this->makeCloseout('1000.00');
        $depositId = $this->createDeposit([$this->buildLine($closeout, '1000.00')])->assertCreated()->json('bank_deposit.id');
        $this->assertTrue($closeout->refresh()->is_fully_deposited);

        $this->voidDeposit($depositId, 'Wrong slip')
            ->assertOk()
            ->assertJsonPath('bank_deposit.status', 'voided')
            ->assertJsonPath('bank_deposit.void_reason', 'Wrong slip')
            ->assertJsonPath('bank_deposit.can_void', false);

        $reversal = JournalEntry::where('source_type', JournalEntry::SOURCE_BANK_DEPOSIT)->whereNotNull('reversal_of_id')->firstOrFail();
        $this->assertSame([self::BUSINESS_DATE, 'Wrong slip'], [$reversal->entry_date->toDateString(), $reversal->reversal_reason]);
        $this->assertNotNull($this->findSourceEntry(JournalEntry::SOURCE_BANK_DEPOSIT, $depositId)->reversed_by_id);
        $closeout->refresh();
        $this->assertSame(['0.00', false], [$closeout->deposited_total, $closeout->is_fully_deposited]);
        $this->assertSame('1000.00', $this->fetchCloseoutDetail($closeout)->json('cashier_closeout.remaining_amount'));
    }

    public function test_voiding_twice_is_refused(): void
    {
        $depositId = $this->createDeposit([$this->buildLine($this->makeCloseout('1000.00'), '300.00')])->assertCreated()->json('bank_deposit.id');
        $this->voidDeposit($depositId)->assertOk();
        $entryCount = JournalEntry::count();

        $this->voidDeposit($depositId)
            ->assertUnprocessable()
            ->assertJsonPath('errors.bank_deposit.0', BankDepositController::ALREADY_VOIDED_MESSAGE);

        $this->assertSame($entryCount, JournalEntry::count());
        $this->voidDeposit(self::MISSING_ID)->assertNotFound();
    }

    public function test_ds_numbers_stay_gapless_when_a_deposit_rolls_back(): void
    {
        $closeout = $this->makeCloseout('1000.00');
        BankDeposit::creating(fn () => throw new RuntimeException('forced failure'));

        $this->createDeposit([$this->buildLine($closeout, '100.00')])->assertStatus(500);

        $this->assertSame(0, BankDeposit::count());
        $this->assertSame(0, DB::table('receipt_counters')->where('series', DepositNumberAllocator::DS_SERIES)->count());
        $this->assertSame('0.00', $closeout->refresh()->deposited_total);
        BankDeposit::flushEventListeners();
        $this->createDeposit([$this->buildLine($closeout, '100.00')])->assertCreated()->assertJsonPath('bank_deposit.deposit_number', 'DS-000001');
    }

    public function test_refused_deposit_consumes_no_number(): void
    {
        $closeout = $this->makeCloseout('1000.00');

        $this->createDeposit([$this->buildLine($closeout, '5000.00')])->assertUnprocessable();

        $this->assertSame(0, DB::table('receipt_counters')->where('series', DepositNumberAllocator::DS_SERIES)->count());
        $this->createDeposit([$this->buildLine($closeout, '100.00')])->assertCreated()->assertJsonPath('bank_deposit.deposit_number', 'DS-000001');
    }

    public function test_deposit_rejects_unverified_closeouts_and_a_date_before_the_business_date(): void
    {
        $draft = CashierCloseout::factory()->create(['business_date' => '2030-08-10', 'counted_cash_total' => '100.00']);
        $submitted = CashierCloseout::factory()->submitted()->create(['business_date' => '2030-08-11', 'counted_cash_total' => '100.00']);
        $verified = $this->makeCloseout('1000.00', '0.00', self::BUSINESS_DATE);

        $this->createDeposit([$this->buildLine($draft, '10.00')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['closeouts.0.cashier_closeout_id' => StoreBankDepositRequest::CLOSEOUT_NOT_VERIFIED_MESSAGE]);
        $this->createDeposit([$this->buildLine($submitted, '10.00')])->assertUnprocessable()->assertJsonValidationErrors(['closeouts.0.cashier_closeout_id']);
        $this->createDeposit([$this->buildLine($verified, '10.00')], ['deposit_date' => '2030-08-14'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.deposit_date.0', StoreBankDepositRequest::DATE_BEFORE_CLOSEOUT_MESSAGE);
        $this->createDeposit([$this->buildLine($verified, '10.00')], ['deposit_date' => self::BUSINESS_DATE])->assertCreated();
    }

    #[DataProvider('provideBadInput')]
    public function test_deposit_rejects_bad_input(string $case): void
    {
        $closeout = $this->makeCloseout('1000.00');
        $payload = $this->buildBadPayload($case, $closeout);

        $this->sendAs($this->adminToken, 'POST', self::DEPOSITS_URL, $payload['body'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$payload['errorKey']]);

        $this->assertSame(0, BankDeposit::count());
    }

    public function test_missing_mapping_and_a_blank_bank_account_is_refused(): void
    {
        $closeout = $this->makeCloseout('1000.00');
        $this->unmapPurpose(PostingMapping::PURPOSE_CASH_IN_BANK);

        $this->createDeposit([$this->buildLine($closeout, '100.00')])
            ->assertUnprocessable()
            ->assertJsonPath('errors.bank_account_id.0', StoreBankDepositRequest::BANK_ACCOUNT_REQUIRED_MESSAGE);
    }

    public function test_undeposited_rows_carry_totals_and_remaining_cash_and_check(): void
    {
        $older = $this->makeCloseout('1000.00', '0.00', '2030-08-10');
        $newer = $this->makeCloseout('500.00', '200.00', '2030-08-12');
        $this->makeCloseout('300.00', '0.00', '2030-08-13')->forceFill(['is_fully_deposited' => true])->save();
        CashierCloseout::factory()->submitted()->create(['business_date' => '2030-08-14', 'counted_cash_total' => '50.00']);
        $this->createDeposit([$this->buildLine($older, '250.00')])->assertCreated();

        $response = $this->fetchUndeposited()->assertOk();

        $this->assertSame([$older->id, $newer->id], array_column($response->json('undeposited_closeouts'), 'id'));
        $this->assertSame(self::CLOSEOUT_ROW_KEYS, array_keys($response->json('undeposited_closeouts.0')));
        $response->assertJsonPath('undeposited_total', '1450.00')
            ->assertJsonPath('undeposited_closeouts.0.remaining_cash_amount', '750.00')
            ->assertJsonPath('undeposited_closeouts.1.remaining_check_amount', '200.00');
    }

    public function test_list_filters_and_shows_the_deposit_keys(): void
    {
        $voided = BankDeposit::factory()->voided()->create(['deposit_number' => 'FD-000111', 'deposit_date' => '2030-08-10', 'slip_reference' => 'ALPHA-1']);
        $valid = BankDeposit::factory()->create(['deposit_number' => 'FD-000222', 'deposit_date' => '2030-08-12', 'slip_reference' => 'BETA-2']);

        $response = $this->sendAs($this->adminToken, 'GET', self::DEPOSITS_URL)->assertOk();
        $this->assertSame([$valid->id, $voided->id], array_column($response->json('bank_deposits'), 'id'));
        $this->assertSame(self::DEPOSIT_KEYS, array_keys($response->json('bank_deposits.0')));
        $this->assertSame(2, $response->json('meta.total'));
        $this->assertSame([$voided->id], $this->listDepositIds('?status=voided'));
        $this->assertSame([$valid->id], $this->listDepositIds('?date_from=2030-08-11'));
        $this->assertSame([$valid->id], $this->listDepositIds('?search=beta'));
        $this->assertSame([$voided->id], $this->listDepositIds('?search=FD-000111'));
        $this->sendAs($this->adminToken, 'GET', self::DEPOSITS_URL.'/'.$valid->id)->assertOk()->assertJsonPath('bank_deposit.deposit_number', 'FD-000222');
        $this->sendAs($this->adminToken, 'GET', self::DEPOSITS_URL.'/'.self::MISSING_ID)->assertNotFound();
    }

    public function test_deposits_cannot_be_edited_or_deleted(): void
    {
        $deposit = BankDeposit::factory()->create();

        $this->sendAs($this->adminToken, 'PUT', self::DEPOSITS_URL.'/'.$deposit->id, ['slip_reference' => 'X'])->assertStatus(405);
        $this->sendAs($this->adminToken, 'DELETE', self::DEPOSITS_URL.'/'.$deposit->id)->assertStatus(405);
    }

    public function test_unposted_deposit_and_deposit_void_events_are_listed(): void
    {
        $closeout = $this->makeCloseout('1000.00');
        $voidedDepositId = $this->createDeposit([$this->buildLine($closeout, '200.00')])->assertCreated()->json('bank_deposit.id');
        BankDeposit::findOrFail($voidedDepositId)->forceFill(['voided_at' => now(), 'voided_by' => User::factory()->accountant()->create()->id, 'void_reason' => 'Direct void'])->save();
        $this->unmapPurpose(PostingMapping::PURPOSE_CASH_CASH);
        $unpostedDepositId = $this->createDeposit([$this->buildLine($closeout, '300.00')], ['bank_account_id' => Account::factory()->create()->id])->assertCreated()->json('bank_deposit.id');

        $events = $this->fetchUnposted($this->adminToken)->assertOk()->json('unposted_events');

        $this->assertSame(
            [[UnpostedEventFinder::TYPE_BANK_DEPOSIT, $unpostedDepositId, null, '300.00', UnpostedEventFinder::REASON_MAPPING_MISSING], [UnpostedEventFinder::TYPE_BANK_DEPOSIT_VOID, $voidedDepositId, null, '200.00', UnpostedEventFinder::REASON_NOT_POSTED]],
            collect($events)->sortBy(fn (array $event) => array_search($event['type'], UnpostedEventFinder::TYPE_ORDER, true))->map(fn (array $event) => [$event['type'], $event['source_id'], $event['student'], $event['amount'], $event['reason']])->values()->all(),
        );
    }

    /** Defensive: unreachable through the close API (month_not_ended), kept to prove the lock. */
    public function test_deposit_in_a_closed_month_succeeds_and_leaves_the_event_unposted(): void
    {
        $closeout = $this->makeCloseout('1000.00');
        AccountingPeriod::factory()->closed()->create(['year' => 2030, 'month' => 8]);

        $depositId = $this->createDeposit([$this->buildLine($closeout, '300.00')])->assertCreated()->json('bank_deposit.id');

        $this->assertNull(JournalEntry::where('source_type', JournalEntry::SOURCE_BANK_DEPOSIT)->first());
        $this->assertSame([[UnpostedEventFinder::TYPE_BANK_DEPOSIT, $depositId, UnpostedEventFinder::REASON_PERIOD_CLOSED]], $this->listUnpostedBriefs());
    }

    /** Defensive: unreachable through the close API (month_not_ended), kept to prove the lock. */
    public function test_void_in_a_closed_month_succeeds_and_leaves_the_reversal_unposted(): void
    {
        $closeout = $this->makeCloseout('1000.00');
        $depositId = $this->createDeposit([$this->buildLine($closeout, '300.00')])->assertCreated()->json('bank_deposit.id');
        AccountingPeriod::factory()->closed()->create(['year' => 2030, 'month' => 8]);

        $this->voidDeposit($depositId, 'Wrong slip')->assertOk()->assertJsonPath('bank_deposit.status', 'voided');

        $this->assertNull($this->findSourceEntry(JournalEntry::SOURCE_BANK_DEPOSIT, $depositId)->reversed_by_id);
        $this->assertSame([[UnpostedEventFinder::TYPE_BANK_DEPOSIT_VOID, $depositId, UnpostedEventFinder::REASON_PERIOD_CLOSED]], $this->listUnpostedBriefs());
    }

    public function test_deposit_entries_are_locked_and_link_to_their_source(): void
    {
        $depositId = $this->createDeposit([$this->buildLine($this->makeCloseout('1000.00'), '100.00')])->assertCreated()->json('bank_deposit.id');
        $entry = $this->findSourceEntry(JournalEntry::SOURCE_BANK_DEPOSIT, $depositId);

        $this->sendAs($this->adminToken, 'GET', self::JOURNAL_ENTRIES_URL.'/'.$entry->id)
            ->assertOk()
            ->assertJsonPath('journal_entry.source_link', ['type' => JournalEntry::SOURCE_BANK_DEPOSIT, 'id' => $depositId])
            ->assertJsonPath('journal_entry.can_reverse', false);
        $this->sendAs($this->adminToken, 'DELETE', self::JOURNAL_ENTRIES_URL.'/'.$entry->id)
            ->assertUnprocessable()
            ->assertJsonPath('errors.entry.0', JournalEntryController::BILLING_LOCKED_MESSAGE);
    }

    #[DataProvider('provideSplits')]
    public function test_deposit_splits_cash_and_check(string $cashAmount, string $checkAmount): void
    {
        $closeout = $this->makeCloseout('1000.00', '500.00');
        $total = (string) BigDecimal::of($cashAmount)->plus($checkAmount)->toScale(2);

        $response = $this->createDeposit([['cashier_closeout_id' => $closeout->id, 'cash_amount' => $cashAmount, 'check_amount' => $checkAmount]])->assertCreated();

        $response->assertJsonPath('bank_deposit.cash_amount', $cashAmount)->assertJsonPath('bank_deposit.check_amount', $checkAmount)->assertJsonPath('bank_deposit.amount', $total);
        $this->assertSame(
            [$cashAmount, $checkAmount, $total],
            [$response->json('bank_deposit.closeouts.0.cash_amount'), $response->json('bank_deposit.closeouts.0.check_amount'), $response->json('bank_deposit.closeouts.0.amount')],
        );
        $closeout->refresh();
        $this->assertSame([$cashAmount, $checkAmount, $total], [$closeout->deposited_cash_total, $closeout->deposited_check_total, $closeout->deposited_total]);
        $entry = $this->findSourceEntry(JournalEntry::SOURCE_BANK_DEPOSIT, $response->json('bank_deposit.id'));
        $this->assertSame(['1020' => [$total, '0.00'], '1010' => ['0.00', $total]], $this->mapLinesByCode($entry));
    }

    public function test_cap_applies_to_cash_and_check_combined(): void
    {
        $closeout = $this->makeCloseout('1000.00', '500.00');

        $this->createDeposit([['cashier_closeout_id' => $closeout->id, 'cash_amount' => '1200.00', 'check_amount' => '300.00']])->assertCreated();

        $this->createDeposit([$this->buildLine($closeout, '0.01')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['closeouts.0.amount' => sprintf(BankDepositController::OVER_CAP_MESSAGE_FORMAT, '0.00')]);
    }

    public function test_void_restores_cash_and_check_remainings(): void
    {
        $closeout = $this->makeCloseout('1000.00', '500.00');
        $depositId = $this->createDeposit([['cashier_closeout_id' => $closeout->id, 'cash_amount' => '400.00', 'check_amount' => '100.00']])->assertCreated()->json('bank_deposit.id');
        $this->fetchCloseoutDetail($closeout)->assertJsonPath('cashier_closeout.remaining_cash_amount', '600.00')->assertJsonPath('cashier_closeout.remaining_check_amount', '400.00');

        $this->voidDeposit($depositId)->assertOk();

        $this->fetchCloseoutDetail($closeout)
            ->assertJsonPath('cashier_closeout.remaining_cash_amount', '1000.00')
            ->assertJsonPath('cashier_closeout.remaining_check_amount', '500.00')
            ->assertJsonPath('cashier_closeout.deposits.0.status', 'voided');
        $this->assertFalse($closeout->refresh()->is_fully_deposited);
    }

    private function makeCloseout(string $cashTotal, string $checkTotal = '0.00', string $businessDate = '2030-08-10'): CashierCloseout
    {
        return CashierCloseout::factory()->verified()->create([
            'business_date' => $businessDate,
            'counted_cash_total' => $cashTotal,
            'counted_check_total' => $checkTotal,
        ]);
    }

    /**
     * @return array{cashier_closeout_id: int, cash_amount: string, check_amount: string}
     */
    private function buildLine(CashierCloseout $closeout, string $cashAmount): array
    {
        return ['cashier_closeout_id' => $closeout->id, 'cash_amount' => $cashAmount, 'check_amount' => '0.00'];
    }

    private function fetchUndeposited(): TestResponse
    {
        return $this->sendAs($this->adminToken, 'GET', self::DEPOSITS_URL.'/undeposited');
    }

    private function fetchCloseoutDetail(CashierCloseout $closeout): TestResponse
    {
        return $this->sendAs($this->adminToken, 'GET', self::CLOSEOUTS_URL.'/'.$closeout->id);
    }

    /**
     * @return list<int>
     */
    private function listDepositIds(string $query): array
    {
        return array_column($this->sendAs($this->adminToken, 'GET', self::DEPOSITS_URL.$query)->assertOk()->json('bank_deposits'), 'id');
    }

    /**
     * @return array{body: array<string, mixed>, errorKey: string}
     */
    private function buildBadPayload(string $case, CashierCloseout $closeout): array
    {
        $line = $this->buildLine($closeout, '100.00');
        $base = ['deposit_date' => self::BUSINESS_DATE, 'slip_reference' => 'SLIP-1', 'closeouts' => [$line]];
        $inactiveBank = Account::factory()->inactive()->create();
        $liabilityBank = Account::factory()->create(['type' => Account::TYPE_LIABILITY, 'subtype' => Account::SUBTYPE_CURRENT_LIABILITY]);

        return match ($case) {
            'empty closeouts' => ['body' => [...$base, 'closeouts' => []], 'errorKey' => 'closeouts'],
            'duplicate closeout id' => ['body' => [...$base, 'closeouts' => [$line, $line]], 'errorKey' => 'closeouts.1.cashier_closeout_id'],
            'cash and check both zero' => ['body' => [...$base, 'closeouts' => [[...$line, 'cash_amount' => '0.00']]], 'errorKey' => 'closeouts.0.amount'],
            'negative cash' => ['body' => [...$base, 'closeouts' => [[...$line, 'cash_amount' => '-1.00']]], 'errorKey' => 'closeouts.0.cash_amount'],
            'negative check' => ['body' => [...$base, 'closeouts' => [[...$line, 'check_amount' => '-1.00']]], 'errorKey' => 'closeouts.0.check_amount'],
            'three decimal cash' => ['body' => [...$base, 'closeouts' => [[...$line, 'cash_amount' => '1.005']]], 'errorKey' => 'closeouts.0.cash_amount'],
            'future deposit date' => ['body' => [...$base, 'deposit_date' => '2030-08-16'], 'errorKey' => 'deposit_date'],
            'missing slip' => ['body' => [...$base, 'slip_reference' => ''], 'errorKey' => 'slip_reference'],
            'inactive bank' => ['body' => [...$base, 'bank_account_id' => $inactiveBank->id], 'errorKey' => 'bank_account_id'],
            'non asset bank' => ['body' => [...$base, 'bank_account_id' => $liabilityBank->id], 'errorKey' => 'bank_account_id'],
            'missing closeout id' => ['body' => [...$base, 'closeouts' => [[...$line, 'cashier_closeout_id' => self::MISSING_ID]]], 'errorKey' => 'closeouts.0.cashier_closeout_id'],
        };
    }
}
