<?php

namespace Tests\Feature;

use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithCloseouts;
use Tests\TestCase;

class CloseoutTotalsTest extends TestCase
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

    public function test_expected_totals_are_grouped_per_method(): void
    {
        $this->payOnBusinessDay($this->cashierToken, '1000.00');
        $this->payOnBusinessDay($this->cashierToken, '500.00');
        $this->payOnBusinessDay($this->cashierToken, '300.00', ['method' => Payment::METHOD_CHECK, 'reference_no' => 'CHK-1']);
        $this->payOnBusinessDay($this->cashierToken, '200.00', ['method' => Payment::METHOD_E_WALLET, 'reference_no' => 'GC-1']);

        $this->fetchMyDay($this->cashierToken)
            ->assertOk()
            ->assertJsonPath('cashier_closeout.expected', [
                'cash' => ['count' => 2, 'total' => '1500.00'],
                'e_wallet' => ['count' => 1, 'total' => '200.00'],
                'bank_transfer' => ['count' => 0, 'total' => '0.00'],
                'check' => ['count' => 1, 'total' => '300.00'],
            ])
            ->assertJsonPath('cashier_closeout.expected_cash_check_total', '1800.00')
            ->assertJsonPath('cashier_closeout.over_short', '-1800.00')
            ->assertJsonPath('cashier_closeout.live_expected', null);
    }

    public function test_voided_payments_are_excluded_from_expected_totals(): void
    {
        $this->payOnBusinessDay($this->cashierToken, '1000.00');
        $voidedPaymentId = $this->payOnBusinessDay($this->cashierToken, '700.00');
        $this->voidPayment($this->cashierToken, $voidedPaymentId)->assertOk();

        $this->fetchMyDay($this->cashierToken)
            ->assertJsonPath('cashier_closeout.expected.cash', ['count' => 1, 'total' => '1000.00']);
    }

    public function test_other_cashiers_and_other_dates_are_excluded(): void
    {
        $otherCashierToken = $this->createTokenFor($this->createCashier(['email' => 'other.cashier@school.test']));
        $this->payOnBusinessDay($this->cashierToken, '1000.00');
        $this->payOnBusinessDay($otherCashierToken, '400.00');
        $this->payOnBusinessDay($this->cashierToken, '300.00', ['payment_date' => '2030-08-14']);

        $this->fetchMyDay($this->cashierToken)
            ->assertJsonPath('cashier_closeout.expected.cash', ['count' => 1, 'total' => '1000.00']);
        $this->fetchMyDay($this->cashierToken, '2030-08-14')
            ->assertJsonPath('cashier_closeout.expected.cash', ['count' => 1, 'total' => '300.00']);
    }

    public function test_my_day_without_a_closeout_returns_an_unsaved_draft(): void
    {
        $response = $this->fetchMyDay($this->cashierToken)->assertOk();
        $closeout = $response->json('cashier_closeout');

        $this->assertSame(self::CLOSEOUT_KEYS, array_keys($closeout));
        $this->assertNull($closeout['id']);
        $this->assertSame(['draft', false, '0.00', '0.00', true], [$closeout['status'], $closeout['is_closed'], $closeout['counted_total'], $closeout['over_short'], $closeout['can_edit']]);
        $this->assertSame(self::DENOMINATION_CODES, array_column($closeout['denominations'], 'code'));
        $this->assertSame([0], array_unique(array_column($closeout['denominations'], 'quantity')));
        $this->assertNull($closeout['ar_range']);
    }

    public function test_detail_lists_ar_range_voided_ars_and_non_cash_references(): void
    {
        $this->payOnBusinessDay($this->cashierToken, '1000.00');
        $voidedPaymentId = $this->payOnBusinessDay($this->cashierToken, '500.00');
        $this->payOnBusinessDay($this->cashierToken, '200.00', ['method' => Payment::METHOD_E_WALLET, 'reference_no' => 'GC-9']);
        $this->voidPayment($this->cashierToken, $voidedPaymentId)->assertOk();
        $this->saveCounts($this->cashierToken, ['bill_1000' => 1])->assertOk();
        $this->submitDay($this->cashierToken, 'Short by the e-wallet')->assertOk();

        $this->fetchMyDay($this->cashierToken)
            ->assertJsonPath('cashier_closeout.ar_range', ['first' => 'AR-000001', 'last' => 'AR-000003'])
            ->assertJsonPath('cashier_closeout.voided_ar_numbers', ['AR-000002'])
            ->assertJsonPath('cashier_closeout.non_cash_payments', [['ar_number' => 'AR-000003', 'method' => 'e_wallet', 'reference_no' => 'GC-9', 'amount' => '200.00']]);
    }

    public function test_my_day_rejects_a_future_or_malformed_date(): void
    {
        $this->fetchMyDay($this->cashierToken, '2030-08-15')->assertOk();
        $this->fetchMyDay($this->cashierToken, '2030-08-16')->assertUnprocessable()->assertJsonValidationErrors(['business_date']);
        $this->fetchMyDay($this->cashierToken, '15-08-2030')->assertUnprocessable()->assertJsonValidationErrors(['business_date']);
    }
}
