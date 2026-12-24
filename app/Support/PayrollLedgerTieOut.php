<?php

namespace App\Support;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\PayItemType;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use App\Models\PostingMapping;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Ties the report totals of a month to what its posted payroll entries credited to 2110, 2100 and 2120. */
class PayrollLedgerTieOut
{
    public const KEY_CONTRIBUTIONS = 'contributions';

    public const KEY_WITHHOLDING_TAX = 'withholding_tax';

    public const KEY_LOANS = 'loans';

    public const ROW_LABELS = [
        self::KEY_CONTRIBUTIONS => 'SSS, PhilHealth and Pag-IBIG contributions',
        self::KEY_WITHHOLDING_TAX => 'Withholding tax on compensation',
        self::KEY_LOANS => 'SSS and Pag-IBIG loans',
    ];

    /**
     * @param  Collection<int, int>  $runIds
     * @param  Collection<int, PayrollRunLine>  $lines  each line's items must be loaded
     */
    public function __construct(private readonly Collection $runIds, private readonly Collection $lines) {}

    /** @return list<array{key: string, label: string, accounts: list<array{code: string, name: string}>, report_total: string, ledger_total: string|null, difference: string|null, is_mapped: bool}> */
    public function build(): array
    {
        $reportTotals = $this->sumReportTotals();
        $accountIdsByRow = $this->loadAccountsByRow();
        $rows = [];

        foreach (self::ROW_LABELS as $key => $label) {
            $rows[] = $this->buildRow($key, ['label' => $label, 'report_total' => $reportTotals[$key], 'account_ids' => $accountIdsByRow[$key]]);
        }

        return $rows;
    }

    /** @return array<string, BigDecimal> */
    private function sumReportTotals(): array
    {
        $items = $this->lines->flatMap(fn (PayrollRunLine $line) => $line->items);
        $loanTypeIds = PayItemType::query()->whereIn('code', PayItemType::REMITTED_LOAN_CODES)->pluck('id');

        return [
            self::KEY_CONTRIBUTIONS => $this->sumItems($items->whereIn('code', PayrollContributionCalculator::CONTRIBUTION_CODES)),
            self::KEY_WITHHOLDING_TAX => $this->sumItems($items->where('kind', PayrollRunItem::KIND_TAX))
                ->minus($this->sumItems($items->where('kind', PayrollRunItem::KIND_EARNING)->where('code', PayItemType::CODE_TAX_REFUND))),
            self::KEY_LOANS => $this->sumItems($items->where('kind', PayrollRunItem::KIND_DEDUCTION)->whereNotNull('employee_loan_id')->whereIn('pay_item_type_id', $loanTypeIds)),
        ];
    }

    /** @param Collection<int, PayrollRunItem> $items */
    private function sumItems(Collection $items): BigDecimal
    {
        return PaymentAllocation::sumAmounts($items->pluck('amount'));
    }

    /** @return array<string, Collection<int, int>> */
    private function loadAccountsByRow(): array
    {
        $mappedAccountIds = PostingMapping::query()
            ->whereIn('purpose', [PostingMapping::PURPOSE_CONTRIBUTIONS_PAYABLE, PostingMapping::PURPOSE_WITHHOLDING_TAX_PAYABLE])
            ->pluck('account_id', 'purpose');
        $loanAccountIds = PayItemType::query()->whereIn('code', PayItemType::REMITTED_LOAN_CODES)->whereNotNull('account_id')->pluck('account_id')->unique()->values();

        return [
            self::KEY_CONTRIBUTIONS => collect([$mappedAccountIds->get(PostingMapping::PURPOSE_CONTRIBUTIONS_PAYABLE)])->filter()->values(),
            self::KEY_WITHHOLDING_TAX => collect([$mappedAccountIds->get(PostingMapping::PURPOSE_WITHHOLDING_TAX_PAYABLE)])->filter()->values(),
            self::KEY_LOANS => $loanAccountIds,
        ];
    }

    /** @param Collection<int, int> $accountIds */
    private function sumLedgerTotal(Collection $accountIds): BigDecimal
    {
        $postedLines = JournalLine::query()
            ->whereIn('account_id', $accountIds)
            ->whereHas('entry', fn (Builder $entryQuery) => $entryQuery
                ->where('status', JournalEntry::STATUS_POSTED)
                ->where('source', JournalEntry::SOURCE_PAYROLL_RUN)
                ->whereIn('source_id', $this->runIds))
            ->get(['debit', 'credit']);

        return PaymentAllocation::sumAmounts($postedLines->pluck('credit'))->minus(PaymentAllocation::sumAmounts($postedLines->pluck('debit')));
    }

    /**
     * @param  array{label: string, report_total: BigDecimal, account_ids: Collection<int, int>}  $parts
     * @return array{key: string, label: string, accounts: list<array{code: string, name: string}>, report_total: string, ledger_total: string|null, difference: string|null, is_mapped: bool}
     */
    private function buildRow(string $key, array $parts): array
    {
        $accounts = Account::query()->whereIn('id', $parts['account_ids'])->orderBy('code')->get(['code', 'name']);
        $row = [
            'key' => $key,
            'label' => $parts['label'],
            'accounts' => $accounts->map(fn (Account $account) => ['code' => $account->code, 'name' => $account->name])->all(),
            'report_total' => AccountBalanceCalculator::formatAmount($parts['report_total']),
            'ledger_total' => null,
            'difference' => null,
            'is_mapped' => $parts['account_ids']->isNotEmpty(),
        ];

        if (! $row['is_mapped']) {
            return $row;
        }

        $ledgerTotal = $this->sumLedgerTotal($parts['account_ids']);

        return [...$row, 'ledger_total' => AccountBalanceCalculator::formatAmount($ledgerTotal), 'difference' => AccountBalanceCalculator::formatAmount($parts['report_total']->minus($ledgerTotal))];
    }
}
