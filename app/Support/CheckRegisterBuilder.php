<?php

namespace App\Support;

use App\Models\DisbursementVoucher;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/** Released and voided vouchers released in a date range, with per-source-account totals that count only the released ones. */
class CheckRegisterBuilder
{
    public function __construct(private readonly string $from, private readonly string $to) {}

    /** @return array{from: string, to: string, rows: list<array<string, mixed>>, totals_by_source_account: list<array<string, mixed>>, totals: array<string, mixed>} */
    public function build(?int $sourceAccountId, ?string $paymentMethod): array
    {
        $vouchers = DisbursementVoucher::query()
            ->with(['payee', 'sourceAccount', 'lines'])
            ->whereIn('disbursement_vouchers.status', DisbursementVoucher::REGISTER_STATUSES)
            // whereDate: the stored date may carry a time part, which would drop the inclusive end day
            ->whereDate('disbursement_vouchers.release_date', '>=', $this->from)
            ->whereDate('disbursement_vouchers.release_date', '<=', $this->to)
            ->when($sourceAccountId !== null, fn ($query) => $query->where('disbursement_vouchers.source_account_id', $sourceAccountId))
            ->when($paymentMethod !== null, fn ($query) => $query->where('disbursement_vouchers.payment_method', $paymentMethod))
            ->orderBy('disbursement_vouchers.release_date')
            ->orderBy('disbursement_vouchers.voucher_number')
            ->get();
        $releasedVouchers = $vouchers->filter(fn (DisbursementVoucher $voucher) => $voucher->isReleased());

        return [
            'from' => $this->from,
            'to' => $this->to,
            'rows' => $vouchers->map(fn (DisbursementVoucher $voucher) => $this->buildRow($voucher))->values()->all(),
            'totals_by_source_account' => $this->buildSourceTotals($releasedVouchers),
            'totals' => $this->sumTotals($releasedVouchers),
        ];
    }

    /** @return array<string, mixed> */
    private function buildRow(DisbursementVoucher $voucher): array
    {
        return [
            'id' => $voucher->id,
            'release_date' => $voucher->release_date->toDateString(),
            'voucher_number' => $voucher->voucher_number,
            'payee' => $voucher->payee->only(['id', 'name']),
            'payment_method' => $voucher->payment_method,
            'check_number' => $voucher->check_number,
            'check_date' => $voucher->check_date?->toDateString(),
            'bank_reference' => $voucher->bank_reference,
            'particulars' => $voucher->particulars,
            'source_account' => $voucher->sourceAccount->only(['id', 'code', 'name']),
            'gross_amount' => AccountBalanceCalculator::formatAmount($voucher->calculateGrossAmount()),
            'withholding_tax_amount' => $voucher->withholding_tax_amount,
            'net_amount' => AccountBalanceCalculator::formatAmount($voucher->calculateNetAmount()),
            'status' => $voucher->status,
            'voided_at' => $voucher->voided_at,
        ];
    }

    /**
     * @param  Collection<int, DisbursementVoucher>  $releasedVouchers
     * @return list<array<string, mixed>>
     */
    private function buildSourceTotals(Collection $releasedVouchers): array
    {
        return $releasedVouchers
            ->groupBy('source_account_id')
            ->sortBy(fn (Collection $group) => $group->first()->sourceAccount->code)
            ->map(fn (Collection $group) => ['source_account' => $group->first()->sourceAccount->only(['id', 'code', 'name']), ...$this->sumTotals($group)])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, DisbursementVoucher>  $releasedVouchers
     * @return array{voucher_count: int, gross_amount: string, withholding_tax_amount: string, net_amount: string}
     */
    private function sumTotals(Collection $releasedVouchers): array
    {
        $grossTotal = $releasedVouchers->reduce(fn (BigDecimal $total, DisbursementVoucher $voucher) => $total->plus($voucher->calculateGrossAmount()), BigDecimal::zero());
        $withholdingTotal = PaymentAllocation::sumAmounts($releasedVouchers->pluck('withholding_tax_amount'));

        return [
            'voucher_count' => $releasedVouchers->count(),
            'gross_amount' => AccountBalanceCalculator::formatAmount($grossTotal),
            'withholding_tax_amount' => AccountBalanceCalculator::formatAmount($withholdingTotal),
            'net_amount' => AccountBalanceCalculator::formatAmount($grossTotal->minus($withholdingTotal)),
        ];
    }
}
