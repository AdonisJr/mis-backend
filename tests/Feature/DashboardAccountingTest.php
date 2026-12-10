<?php

namespace Tests\Feature;

use App\Models\CashierCloseout;
use App\Models\DisbursementVoucher;
use App\Models\DisbursementVoucherLine;
use App\Models\JournalEntry;
use App\Models\PostingMapping;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithDashboard;
use Tests\Feature\Concerns\InteractsWithReports;
use Tests\TestCase;

class DashboardAccountingTest extends TestCase
{
    use InteractsWithDashboard;
    use InteractsWithReports;
    use RefreshDatabase;

    private const TODAY = '2030-07-15';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAssessmentFixtures();
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 10:00:00', self::MANILA));
    }

    /** @return array<string, mixed> */
    private function fetchAccounting(): array
    {
        return $this->fetchDashboard($this->adminToken, 'accounting')->assertOk()->json('accounting');
    }

    /**
     * @param  list<string>  $lineAmounts
     */
    private function createVoucher(DisbursementVoucher $voucher, array $lineAmounts): DisbursementVoucher
    {
        foreach ($lineAmounts as $lineAmount) {
            DisbursementVoucherLine::factory()->create(['disbursement_voucher_id' => $voucher->id, 'amount' => $lineAmount]);
        }

        return $voucher;
    }

    public function test_keys_and_empty_values(): void
    {
        $accounting = $this->fetchAccounting();

        $this->assertSame(self::DASHBOARD_ACCOUNTING_KEYS, array_keys($accounting));
        $this->assertSame(self::DASHBOARD_CASH_KEYS, array_keys($accounting['cash_on_hand']));
        $this->assertSame(self::TODAY, $accounting['as_of']);
        $this->assertTrue($accounting['cash_on_hand']['is_mapped']);
        $this->assertSame('1010', (string) $accounting['cash_on_hand']['account']['code']);
        $this->assertSame('0.00', $accounting['cash_on_hand']['balance']);
        $this->assertSame(self::DASHBOARD_VOUCHER_KEYS, array_keys($accounting['vouchers_awaiting_approval']));
        $this->assertSame(['count' => 0, 'gross_total' => '0.00', 'net_total' => '0.00'], $accounting['vouchers_awaiting_release']);
        $this->assertSame(['count' => 0, 'total' => '0.00'], $accounting['undeposited_closeouts']);
        $this->assertSame(0, $accounting['draft_journal_entry_count']);
    }

    public function test_cash_balances_match_the_trial_balance(): void
    {
        $this->seedBillingLedger();
        $this->postManualEntry(self::TODAY, [['1020', '600.00', self::ZERO], ['1010', self::ZERO, '600.00']]);

        $accounting = $this->fetchAccounting();
        $trialRows = $this->keyRowsByCode($this->fetchReport('trial-balance', 'as_of='.self::TODAY)->assertOk()->json('trial_balance.rows'));

        foreach (['cash_on_hand' => '1010', 'cash_in_bank' => '1020'] as $card => $code) {
            $expected = bcsub($trialRows[$code]['debit'], $trialRows[$code]['credit'], 2);
            $this->assertSame($expected, $accounting[$card]['balance'], $card);
        }
        $this->assertSame('600.00', $accounting['cash_in_bank']['balance']);
    }

    public function test_unmapped_cash_in_bank_is_reported_unmapped(): void
    {
        $this->unmapPurpose(PostingMapping::PURPOSE_CASH_IN_BANK);

        $accounting = $this->fetchAccounting();

        $this->assertSame(['is_mapped' => false, 'account' => null, 'balance' => null], $accounting['cash_in_bank']);
        $this->assertTrue($accounting['cash_on_hand']['is_mapped']);
    }

    public function test_voucher_counts_and_totals_by_status(): void
    {
        $this->createVoucher(DisbursementVoucher::factory()->create(), ['4000.00', '600.00']);
        $this->createVoucher(DisbursementVoucher::factory()->approved()->create(['withholding_tax_amount' => '200.00']), ['4000.00']);
        $this->createVoucher(DisbursementVoucher::factory()->released()->create(), ['1234.00']);
        $this->createVoucher(DisbursementVoucher::factory()->cancelled()->create(), ['1234.00']);
        $this->createVoucher(DisbursementVoucher::factory()->voided()->create(), ['1234.00']);

        $accounting = $this->fetchAccounting();

        $this->assertSame(['count' => 1, 'gross_total' => '4600.00', 'net_total' => '4600.00'], $accounting['vouchers_awaiting_approval']);
        $this->assertSame(['count' => 1, 'gross_total' => '4000.00', 'net_total' => '3800.00'], $accounting['vouchers_awaiting_release']);
    }

    public function test_unposted_event_count_matches_the_unposted_list(): void
    {
        $this->unmapPurpose(PostingMapping::PURPOSE_CASH_CASH);
        $this->seedBillingLedger();

        $listedTotal = $this->fetchUnposted($this->adminToken)->assertOk()->json('meta.total');

        $this->assertGreaterThan(0, $listedTotal);
        $this->assertSame($listedTotal, $this->fetchAccounting()['unposted_event_count']);
    }

    public function test_undeposited_closeouts_match_the_undeposited_list(): void
    {
        CashierCloseout::factory()->verified()->create(['business_date' => '2030-07-10', 'counted_cash_total' => '2500.00']);
        CashierCloseout::factory()->submitted()->create(['business_date' => '2030-07-11', 'counted_cash_total' => '900.00']);

        $undeposited = $this->sendAs($this->adminToken, 'GET', '/api/mis/bank-deposits/undeposited')->assertOk();
        $card = $this->fetchAccounting()['undeposited_closeouts'];

        $this->assertSame(['count' => 1, 'total' => '2500.00'], $card);
        $this->assertSame(count($undeposited->json('undeposited_closeouts')), $card['count']);
        $this->assertSame($undeposited->json('undeposited_total'), $card['total']);
    }

    public function test_draft_journal_entries_are_counted(): void
    {
        JournalEntry::factory()->count(2)->create();
        JournalEntry::factory()->posted()->create();

        $this->assertSame(2, $this->fetchAccounting()['draft_journal_entry_count']);
    }
}
