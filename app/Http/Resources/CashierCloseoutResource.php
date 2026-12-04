<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\BuildsAssessmentSummaries;
use App\Models\BankDeposit;
use App\Models\CashierCloseout;
use App\Models\CashierCloseoutDenomination;
use App\Models\Payment;
use App\Support\CloseoutTotalsCalculator;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/** @mixin CashierCloseout */
class CashierCloseoutResource extends JsonResource
{
    use BuildsAssessmentSummaries;

    private const MONEY_SCALE = 2;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $dayPayments = $this->getDayPayments();
        $liveExpected = CloseoutTotalsCalculator::buildExpected($dayPayments);
        $expected = $this->isClosed() ? $this->expected_snapshot : $liveExpected;
        $viewer = $request->user();

        return [
            'id' => $this->id,
            'cashier' => $this->buildUserSummary($this->cashier),
            'business_date' => $this->business_date->toDateString(),
            'status' => $this->status,
            'is_closed' => $this->isClosed(),
            'expected' => $expected,
            'expected_cash_check_total' => (string) CloseoutTotalsCalculator::sumCashAndCheck($expected),
            'live_expected' => $this->isClosed() && $this->is_changed_after_close ? $liveExpected : null,
            'counted_cash_total' => $this->counted_cash_total,
            'counted_check_total' => $this->counted_check_total,
            'counted_total' => (string) $this->calculateCountedTotal(),
            'over_short' => $this->isClosed() ? $this->over_short : (string) CloseoutTotalsCalculator::calculateOverShort($this->resource, $liveExpected),
            'remark' => $this->remark,
            'is_changed_after_close' => $this->is_changed_after_close,
            'denominations' => $this->buildDenominationRows(),
            'ar_range' => $this->buildArRange($dayPayments),
            'voided_ar_numbers' => $dayPayments->filter(fn (Payment $payment) => $payment->isVoided())->pluck('ar_number')->values()->all(),
            'non_cash_payments' => $this->buildNonCashRows($dayPayments),
            'deposits' => $this->buildDepositRows(),
            'deposited_total' => $this->deposited_total,
            'remaining_amount' => (string) $this->calculateRemainingAmount(),
            'remaining_cash_amount' => (string) $this->calculateRemainingCashAmount(),
            'remaining_check_amount' => (string) $this->calculateRemainingCheckAmount(),
            'submitted_at' => $this->submitted_at,
            'submitted_by' => $this->buildUserSummary($this->submitter),
            'verified_at' => $this->verified_at,
            'verified_by' => $this->buildUserSummary($this->verifier),
            'reopened_at' => $this->reopened_at,
            'reopened_by' => $this->buildUserSummary($this->reopener),
            'reopen_reason' => $this->reopen_reason,
            'can_edit' => $this->isDraft() && $viewer->id === $this->cashier_id,
            'can_verify' => $this->isSubmitted() && $this->canBeReviewedBy($viewer),
            'can_reopen' => $this->isSubmitted() && $this->canBeReviewedBy($viewer),
        ];
    }

    /** @return list<array{code: string, kind: string, value: string, quantity: int, amount: string}> */
    private function buildDenominationRows(): array
    {
        $quantitiesByCode = $this->denominations->pluck('quantity', 'denomination');

        return array_map(function (string $code) use ($quantitiesByCode) {
            $denomination = CashierCloseoutDenomination::DENOMINATIONS[$code];
            $quantity = (int) $quantitiesByCode->get($code, 0);

            return [
                'code' => $code,
                'kind' => $denomination['kind'],
                'value' => $denomination['value'],
                'quantity' => $quantity,
                'amount' => (string) BigDecimal::of($denomination['value'])->multipliedBy($quantity)->toScale(self::MONEY_SCALE),
            ];
        }, CashierCloseoutDenomination::CODES);
    }

    /**
     * @param  Collection<int, Payment>  $dayPayments
     * @return array{first: string, last: string}|null
     */
    private function buildArRange(Collection $dayPayments): ?array
    {
        if ($dayPayments->isEmpty()) {
            return null;
        }

        return ['first' => $dayPayments->first()->ar_number, 'last' => $dayPayments->last()->ar_number];
    }

    /**
     * @param  Collection<int, Payment>  $dayPayments
     * @return list<array{ar_number: string, method: string, reference_no: string|null, amount: string}>
     */
    private function buildNonCashRows(Collection $dayPayments): array
    {
        return $dayPayments
            ->reject(fn (Payment $payment) => $payment->isVoided() || $payment->method === Payment::METHOD_CASH)
            ->map(fn (Payment $payment) => [
                'ar_number' => $payment->ar_number,
                'method' => $payment->method,
                'reference_no' => $payment->reference_no,
                'amount' => $payment->amount,
            ])
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function buildDepositRows(): array
    {
        return $this->deposits->map(fn (BankDeposit $deposit) => [
            'id' => $deposit->id,
            'deposit_number' => $deposit->deposit_number,
            'deposit_date' => $deposit->deposit_date->toDateString(),
            'cash_amount' => $deposit->pivot->cash_amount,
            'check_amount' => $deposit->pivot->check_amount,
            'amount' => $deposit->pivot->amount,
            'status' => $deposit->isVoided() ? BankDeposit::STATUS_VOIDED : BankDeposit::STATUS_VALID,
        ])->values()->all();
    }
}
