<?php

namespace Tests\Feature;

use App\Http\Controllers\PaymentController;
use App\Models\CashierCloseout;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\InteractsWithCloseouts;
use Tests\TestCase;

class CloseoutPaymentLockTest extends TestCase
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

    public function test_cashier_cannot_record_into_a_submitted_day(): void
    {
        $this->submitDay($this->cashierToken)->assertOk();

        $this->recordPayment($this->cashierToken, $this->buildPaymentPayload($this->assessment['id']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.payment_date.0', PaymentController::DAY_CLOSED_MESSAGE);

        $this->assertSame(0, Payment::count());
    }

    public function test_cashier_cannot_record_into_a_verified_day(): void
    {
        $this->createVerifiedCloseout($this->cashierToken, []);

        $this->recordPayment($this->cashierToken, $this->buildPaymentPayload($this->assessment['id']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.payment_date.0', PaymentController::DAY_CLOSED_MESSAGE);
        $this->recordPayment($this->cashierToken, $this->buildPaymentPayload($this->assessment['id'], ['payment_date' => '2030-08-14']))->assertCreated();
    }

    public function test_cashier_can_record_into_a_draft_day(): void
    {
        $this->saveCounts($this->cashierToken, ['bill_1000' => 1])->assertOk();

        $this->recordPayment($this->cashierToken, $this->buildPaymentPayload($this->assessment['id']))->assertCreated();

        $this->assertFalse(CashierCloseout::firstOrFail()->is_changed_after_close);
    }

    public function test_cashier_cannot_void_on_a_submitted_day(): void
    {
        $paymentId = $this->payOnBusinessDay($this->cashierToken);
        $this->saveCounts($this->cashierToken, ['bill_1000' => 1])->assertOk();
        $this->submitDay($this->cashierToken)->assertOk();

        $this->voidPayment($this->cashierToken, $paymentId)
            ->assertUnprocessable()
            ->assertJsonPath('errors.payment.0', PaymentController::DAY_CLOSED_MESSAGE);

        $this->assertNull(Payment::findOrFail($paymentId)->voided_at);
    }

    public function test_admin_recording_into_the_admins_own_closed_day_flags_only_the_admins_closeout(): void
    {
        $this->submitDay($this->cashierToken)->assertOk();
        $this->submitDay($this->adminToken)->assertOk();

        $this->recordPayment($this->adminToken, $this->buildPaymentPayload($this->assessment['id']))->assertCreated();

        $adminId = User::where('email', 'acting@admin.test')->value('id');
        $this->assertTrue(CashierCloseout::where('cashier_id', $adminId)->firstOrFail()->is_changed_after_close);
        $this->assertFalse(CashierCloseout::where('cashier_id', '!=', $adminId)->firstOrFail()->is_changed_after_close);
    }

    public function test_admin_voiding_a_cashiers_payment_on_a_closed_day_flags_the_cashiers_closeout(): void
    {
        $paymentId = $this->payOnBusinessDay($this->cashierToken);
        $this->saveCounts($this->cashierToken, ['bill_1000' => 1])->assertOk();
        $this->submitDay($this->cashierToken)->assertOk();

        $this->voidPayment($this->adminToken, $paymentId)->assertOk();

        $this->assertTrue(CashierCloseout::firstOrFail()->is_changed_after_close);
    }

    public function test_can_void_is_false_for_the_cashier_on_a_closed_day_in_list_and_ledger(): void
    {
        $this->payOnBusinessDay($this->cashierToken);
        $this->fetchPayments($this->cashierToken)->assertJsonPath('payments.0.can_void', true);
        $this->saveCounts($this->cashierToken, ['bill_1000' => 1])->assertOk();
        $this->submitDay($this->cashierToken)->assertOk();

        $this->fetchPayments($this->cashierToken)->assertJsonPath('payments.0.can_void', false);
        $this->fetchLedger($this->cashierToken, $this->assessment)->assertJsonPath('ledger.payments.0.can_void', false);
        $this->fetchPayments($this->adminToken)->assertJsonPath('payments.0.can_void', true);
        $this->fetchLedger($this->adminToken, $this->assessment)->assertJsonPath('ledger.payments.0.can_void', true);
    }

    public function test_another_cashiers_closed_day_does_not_lock(): void
    {
        $otherCashierToken = $this->createTokenFor($this->createCashier(['email' => 'other.cashier@school.test']));
        $this->submitDay($otherCashierToken)->assertOk();

        $this->recordPayment($this->cashierToken, $this->buildPaymentPayload($this->assessment['id']))->assertCreated();
    }

    public function test_a_flagged_closeout_shows_live_expected_beside_the_snapshot(): void
    {
        $paymentId = $this->payOnBusinessDay($this->cashierToken);
        $this->saveCounts($this->cashierToken, ['bill_1000' => 1])->assertOk();
        $this->submitDay($this->cashierToken)->assertOk();
        $this->voidPayment($this->adminToken, $paymentId)->assertOk();

        $this->fetchMyDay($this->cashierToken)
            ->assertJsonPath('cashier_closeout.is_changed_after_close', true)
            ->assertJsonPath('cashier_closeout.expected.cash.total', '1000.00')
            ->assertJsonPath('cashier_closeout.live_expected.cash.total', '0.00')
            ->assertJsonPath('cashier_closeout.over_short', '0.00');
    }

    public function test_payment_list_query_count_stays_flat_with_closed_days(): void
    {
        $this->payOnBusinessDay($this->cashierToken);
        $this->saveCounts($this->cashierToken, ['bill_1000' => 1])->assertOk();
        $this->submitDay($this->cashierToken)->assertOk();

        DB::enableQueryLog();
        $this->fetchPayments($this->cashierToken)->assertOk()->assertJsonCount(1, 'payments');
        $singleRowCount = $this->countQueriesWithoutTokens();

        Payment::factory()->count(3)->create(['assessment_id' => $this->assessment['id'], 'recorded_by' => User::where('email', self::CASHIER_EMAIL)->value('id'), 'payment_date' => self::BUSINESS_DATE]);
        DB::flushQueryLog();
        $this->fetchPayments($this->cashierToken)->assertOk()->assertJsonCount(4, 'payments');

        $this->assertSame($singleRowCount, $this->countQueriesWithoutTokens());
    }
}
