<?php

namespace App\Support;

use App\Models\Account;
use App\Models\DisbursementVoucher;
use App\Models\JournalEntry;
use App\Models\PostingMapping;
use Illuminate\Support\Collection;

/** Accounting cards: cash balances, vouchers waiting on a decision, and the posting backlog. */
class AccountingDashboardBuilder
{
    public function __construct(private readonly string $today) {}

    /** @return array<string, mixed> */
    public function build(): array
    {
        $accountsByPurpose = PostingMapping::loadAccountsByPurpose();
        $vouchersByStatus = DisbursementVoucher::query()
            ->with('lines')
            ->whereIn('disbursement_vouchers.status', [DisbursementVoucher::STATUS_DRAFT, DisbursementVoucher::STATUS_APPROVED])
            ->get()
            ->groupBy('status');

        return [
            'as_of' => $this->today,
            'cash_on_hand' => $this->buildCashCard($accountsByPurpose->get(PostingMapping::PURPOSE_CASH_CASH)),
            'cash_in_bank' => $this->buildCashCard($accountsByPurpose->get(PostingMapping::PURPOSE_CASH_IN_BANK)),
            'vouchers_awaiting_approval' => $this->summariseVouchers($vouchersByStatus->get(DisbursementVoucher::STATUS_DRAFT, collect())),
            'vouchers_awaiting_release' => $this->summariseVouchers($vouchersByStatus->get(DisbursementVoucher::STATUS_APPROVED, collect())),
            'unposted_event_count' => (new UnpostedEventFinder)->listEventKeys()->count(),
            'undeposited_closeouts' => $this->buildUndepositedCard(),
            'draft_journal_entry_count' => JournalEntry::where('status', JournalEntry::STATUS_DRAFT)->count(),
        ];
    }

    /** @return array{is_mapped: bool, account: array<string, mixed>|null, balance: string|null} */
    private function buildCashCard(?Account $account): array
    {
        if ($account === null) {
            return ['is_mapped' => false, 'account' => null, 'balance' => null];
        }

        return [
            'is_mapped' => true,
            'account' => $account->only(['id', 'code', 'name']),
            'balance' => AccountBalanceCalculator::formatAmount(AccountBalanceCalculator::calculateBalanceAsOf($account, $this->today)),
        ];
    }

    /**
     * @param  Collection<int, DisbursementVoucher>  $vouchers
     * @return array{count: int, gross_total: string, net_total: string}
     */
    private function summariseVouchers(Collection $vouchers): array
    {
        $grossAmounts = $vouchers->map(fn (DisbursementVoucher $voucher) => (string) $voucher->calculateGrossAmount());
        $netAmounts = $vouchers->map(fn (DisbursementVoucher $voucher) => (string) $voucher->calculateNetAmount());

        return [
            'count' => $vouchers->count(),
            'gross_total' => AccountBalanceCalculator::formatAmount(PaymentAllocation::sumAmounts($grossAmounts)),
            'net_total' => AccountBalanceCalculator::formatAmount(PaymentAllocation::sumAmounts($netAmounts)),
        ];
    }

    /** @return array{count: int, total: string} */
    private function buildUndepositedCard(): array
    {
        $undeposited = UndepositedCollectionsBuilder::build();

        return ['count' => $undeposited['closeouts']->count(), 'total' => $undeposited['undeposited_total']];
    }
}
