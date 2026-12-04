<?php

namespace App\Support;

use App\Models\CashierCloseout;
use App\Models\CashierCloseoutDenomination;
use App\Models\Payment;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/** Day-end math for a cashier closeout: the day's payments, expected totals per method, counted cash and over/short. */
class CloseoutTotalsCalculator
{
    private const MONEY_SCALE = 2;

    /** @return Collection<int, Payment> */
    public static function listDayPayments(CashierCloseout $closeout): Collection
    {
        return Payment::where('recorded_by', $closeout->cashier_id)
            ->whereDate('payment_date', $closeout->business_date->toDateString())
            ->orderBy('ar_number')
            ->get(['id', 'ar_number', 'amount', 'method', 'reference_no', 'voided_at']);
    }

    /**
     * Valid payments only, every method present.
     *
     * @param  Collection<int, Payment>  $dayPayments
     * @return array<string, array{count: int, total: string}>
     */
    public static function buildExpected(Collection $dayPayments): array
    {
        $validPayments = $dayPayments->reject(fn (Payment $payment) => $payment->isVoided());
        $expected = [];

        foreach (Payment::METHODS as $method) {
            $methodPayments = $validPayments->where('method', $method);
            $expected[$method] = [
                'count' => $methodPayments->count(),
                'total' => (string) PaymentAllocation::sumAmounts($methodPayments->pluck('amount'))->toScale(self::MONEY_SCALE),
            ];
        }

        return $expected;
    }

    /** @param  array<string, array{count: int, total: string}>  $expected */
    public static function sumCashAndCheck(array $expected): BigDecimal
    {
        return PaymentAllocation::sumAmounts([$expected[Payment::METHOD_CASH]['total'], $expected[Payment::METHOD_CHECK]['total']])->toScale(self::MONEY_SCALE);
    }

    /** @param  array<string, int|string>  $quantitiesByCode */
    public static function sumCountedCash(array $quantitiesByCode): BigDecimal
    {
        $countedCash = BigDecimal::zero();

        foreach (CashierCloseoutDenomination::DENOMINATIONS as $code => $denomination) {
            $quantity = (int) ($quantitiesByCode[$code] ?? 0);
            $countedCash = $countedCash->plus(BigDecimal::of($denomination['value'])->multipliedBy($quantity));
        }

        return $countedCash->toScale(self::MONEY_SCALE);
    }

    /**
     * Negative is a shortage.
     *
     * @param  array<string, array{count: int, total: string}>  $expected
     */
    public static function calculateOverShort(CashierCloseout $closeout, array $expected): BigDecimal
    {
        return $closeout->calculateCountedTotal()->minus(self::sumCashAndCheck($expected))->toScale(self::MONEY_SCALE);
    }
}
