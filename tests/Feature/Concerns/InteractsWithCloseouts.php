<?php

namespace Tests\Feature\Concerns;

use App\Models\CashierCloseout;
use App\Models\JournalEntry;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;

trait InteractsWithCloseouts
{
    use InteractsWithBillingPosting;

    private const CLOSEOUTS_URL = '/api/mis/cashier-closeouts';

    private const DEPOSITS_URL = '/api/mis/bank-deposits';

    private const BUSINESS_DATE = '2030-08-15';

    private const CLOSEOUT_KEYS = [
        'id', 'cashier', 'business_date', 'status', 'is_closed', 'expected', 'expected_cash_check_total', 'live_expected', 'counted_cash_total', 'counted_check_total',
        'counted_total', 'over_short', 'remark', 'is_changed_after_close', 'denominations', 'ar_range', 'voided_ar_numbers', 'non_cash_payments', 'deposits', 'deposited_total',
        'remaining_amount', 'remaining_cash_amount', 'remaining_check_amount', 'submitted_at', 'submitted_by', 'verified_at', 'verified_by', 'reopened_at', 'reopened_by',
        'reopen_reason', 'can_edit', 'can_verify', 'can_reopen',
    ];

    private const CLOSEOUT_ROW_KEYS = [
        'id', 'cashier', 'business_date', 'status', 'expected_cash_check_total', 'counted_total', 'over_short', 'remark', 'is_changed_after_close', 'deposited_total',
        'remaining_amount', 'remaining_cash_amount', 'remaining_check_amount', 'submitted_at', 'verified_at',
    ];

    private const DEPOSIT_KEYS = [
        'id', 'deposit_number', 'deposit_date', 'bank_account', 'slip_reference', 'cash_amount', 'check_amount', 'amount', 'remarks', 'closeouts', 'status',
        'recorded_by', 'created_at', 'voided_at', 'voided_by', 'void_reason', 'can_void',
    ];

    private const DENOMINATION_CODES = ['bill_1000', 'bill_500', 'bill_200', 'bill_100', 'bill_50', 'bill_20', 'coin_20', 'coin_10', 'coin_5', 'coin_1', 'coin_0_25'];

    private function freezeBusinessDay(): void
    {
        $this->travelTo(CarbonImmutable::parse(self::BUSINESS_DATE.' 10:00:00', self::MANILA));
    }

    /**
     * @param  array<string, int>  $quantitiesByCode
     */
    private function saveCounts(string $token, array $quantitiesByCode, string $checkTotal = '0.00', string $businessDate = self::BUSINESS_DATE): TestResponse
    {
        return $this->sendAs($token, 'PUT', self::CLOSEOUTS_URL.'/my-day/counts', [
            'business_date' => $businessDate,
            'denominations' => $quantitiesByCode,
            'counted_check_total' => $checkTotal,
        ]);
    }

    private function submitDay(string $token, ?string $remark = null, string $businessDate = self::BUSINESS_DATE): TestResponse
    {
        return $this->sendAs($token, 'PUT', self::CLOSEOUTS_URL.'/my-day/submit', ['business_date' => $businessDate, 'remark' => $remark]);
    }

    private function fetchMyDay(string $token, string $businessDate = self::BUSINESS_DATE): TestResponse
    {
        return $this->sendAs($token, 'GET', self::CLOSEOUTS_URL.'/my-day?business_date='.$businessDate);
    }

    private function verifyCloseout(string $token, int $closeoutId): TestResponse
    {
        return $this->sendAs($token, 'PUT', self::CLOSEOUTS_URL.'/'.$closeoutId.'/verify');
    }

    private function reopenCloseout(string $token, int $closeoutId, string $reason = 'Recount needed'): TestResponse
    {
        return $this->sendAs($token, 'PUT', self::CLOSEOUTS_URL.'/'.$closeoutId.'/reopen', ['reason' => $reason]);
    }

    /** Pays on the business day through the endpoint and returns the payment id. */
    private function payOnBusinessDay(string $token, string $amount = '1000.00', array $paymentFields = []): int
    {
        return $this->recordPayment($token, $this->buildPaymentPayload($this->assessment['id'], ['amount' => $amount, ...$paymentFields]))->assertCreated()->json('payment.id');
    }

    /**
     * Counts, submits (with a remark, so an over or short day passes) and verifies through the endpoints.
     *
     * @param  array<string, int>  $quantitiesByCode
     */
    private function createVerifiedCloseout(string $cashToken, array $quantitiesByCode, string $checkTotal = '0.00'): CashierCloseout
    {
        $this->saveCounts($cashToken, $quantitiesByCode, $checkTotal)->assertOk();
        $closeoutId = $this->submitDay($cashToken, 'Counted')->assertOk()->json('cashier_closeout.id');
        $this->verifyCloseout($this->adminToken, $closeoutId)->assertOk();

        return CashierCloseout::findOrFail($closeoutId);
    }

    /**
     * @param  list<array{cashier_closeout_id: int, cash_amount: string, check_amount: string}>  $lines
     * @param  array<string, mixed>  $depositFields
     */
    private function createDeposit(array $lines, array $depositFields = []): TestResponse
    {
        return $this->sendAs($this->adminToken, 'POST', self::DEPOSITS_URL, [
            'deposit_date' => self::BUSINESS_DATE,
            'slip_reference' => 'SLIP-1',
            'closeouts' => $lines,
            ...$depositFields,
        ]);
    }

    private function voidDeposit(int $depositId, string $reason = 'Wrong slip'): TestResponse
    {
        return $this->sendAs($this->adminToken, 'PUT', self::DEPOSITS_URL.'/'.$depositId.'/void', ['void_reason' => $reason]);
    }

    private function findSourceEntry(string $sourceType, int $sourceId): ?JournalEntry
    {
        return JournalEntry::where('source_type', $sourceType)->where('source_id', $sourceId)->whereNull('reversal_of_id')->first();
    }
}
