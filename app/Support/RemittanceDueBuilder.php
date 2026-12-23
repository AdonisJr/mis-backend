<?php

namespace App\Support;

use App\Models\DisbursementVoucher;
use App\Models\DisbursementVoucherLine;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\StatutoryTableVersion;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** What the school owes each agency for a month's posted payroll, less what released vouchers tagged for that agency and month have paid. */
class RemittanceDueBuilder
{
    private const AGENCY_BY_VERSION_AGENCY = [
        StatutoryTableVersion::AGENCY_SSS => DisbursementVoucherLine::AGENCY_SSS,
        StatutoryTableVersion::AGENCY_PHILHEALTH => DisbursementVoucherLine::AGENCY_PHILHEALTH,
        StatutoryTableVersion::AGENCY_PAGIBIG => DisbursementVoucherLine::AGENCY_PAGIBIG,
        StatutoryTableVersion::AGENCY_BIR_WITHHOLDING => DisbursementVoucherLine::AGENCY_BIR,
    ];

    private const SHARE_KINDS = [PayrollRunItem::KIND_EMPLOYEE_SHARE, PayrollRunItem::KIND_EMPLOYER_SHARE];

    private const MONTH_KEY_FORMAT = '%04d-%02d';

    private const MONTH_START_FORMAT = '%04d-%02d-01';

    public function __construct(private readonly int $year, private readonly int $month) {}

    /** @return array{month: string, run_count: int, rows: list<array<string, string>>, totals: array<string, string>} */
    public function build(): array
    {
        $owedByAgency = $this->sumOwedByAgency();
        $paidByAgency = $this->sumPaidByAgency();
        $rows = array_map(fn (string $agency) => $this->buildRow($agency, $owedByAgency, $paidByAgency), DisbursementVoucherLine::REMITTANCE_AGENCIES);

        return [
            'month' => sprintf(self::MONTH_KEY_FORMAT, $this->year, $this->month),
            'run_count' => $this->filterRuns(PayrollRun::query())->count(),
            'rows' => $rows,
            'totals' => $this->sumTotals($rows),
        ];
    }

    /** @return Collection<string, BigDecimal> */
    private function sumOwedByAgency(): Collection
    {
        $versionAgencies = StatutoryTableVersion::pluck('agency', 'id');
        $owedItems = PayrollRunItem::query()
            ->whereHas('line.run', fn (Builder $runQuery) => $this->filterRuns($runQuery))
            ->where(fn (Builder $query) => $query
                ->whereIn('kind', [...self::SHARE_KINDS, PayrollRunItem::KIND_TAX])
                ->orWhere(fn (Builder $loanQuery) => $loanQuery->where('kind', PayrollRunItem::KIND_DEDUCTION)->whereNotNull('employee_loan_id')))
            ->get(['kind', 'amount', 'statutory_table_version_id']);

        return $owedItems
            ->groupBy(fn (PayrollRunItem $item) => $this->resolveAgency($item, $versionAgencies))
            ->map(fn (Collection $agencyItems) => PaymentAllocation::sumAmounts($agencyItems->pluck('amount')));
    }

    /** @param  Collection<int, string>  $versionAgencies */
    private function resolveAgency(PayrollRunItem $item, Collection $versionAgencies): string
    {
        return match (true) {
            $item->kind === PayrollRunItem::KIND_TAX => DisbursementVoucherLine::AGENCY_BIR,
            $item->kind === PayrollRunItem::KIND_DEDUCTION => DisbursementVoucherLine::AGENCY_LOANS,
            default => self::AGENCY_BY_VERSION_AGENCY[$versionAgencies->get($item->statutory_table_version_id)] ?? '',
        };
    }

    /** @return Collection<string, BigDecimal> */
    private function sumPaidByAgency(): Collection
    {
        return DisbursementVoucherLine::query()
            ->whereNotNull('remittance_agency')
            ->where('remittance_month', sprintf(self::MONTH_KEY_FORMAT, $this->year, $this->month))
            ->whereHas('voucher', fn (Builder $query) => $query->where('disbursement_vouchers.status', DisbursementVoucher::STATUS_RELEASED))
            ->get(['remittance_agency', 'amount'])
            ->groupBy('remittance_agency')
            ->map(fn (Collection $agencyLines) => PaymentAllocation::sumAmounts($agencyLines->pluck('amount')));
    }

    /**
     * @param  Collection<string, BigDecimal>  $owedByAgency
     * @param  Collection<string, BigDecimal>  $paidByAgency
     * @return array<string, string>
     */
    private function buildRow(string $agency, Collection $owedByAgency, Collection $paidByAgency): array
    {
        $owed = $owedByAgency->get($agency, BigDecimal::zero());
        $paid = $paidByAgency->get($agency, BigDecimal::zero());

        return [
            'agency' => $agency,
            'label' => DisbursementVoucherLine::REMITTANCE_AGENCY_LABELS[$agency],
            'owed' => AccountBalanceCalculator::formatAmount($owed),
            'paid' => AccountBalanceCalculator::formatAmount($paid),
            'due' => AccountBalanceCalculator::formatAmount($owed->minus($paid)),
        ];
    }

    /**
     * @param  list<array<string, string>>  $rows
     * @return array<string, string>
     */
    private function sumTotals(array $rows): array
    {
        $totals = [];

        foreach (['owed', 'paid', 'due'] as $column) {
            $totals[$column] = AccountBalanceCalculator::formatAmount(PaymentAllocation::sumAmounts(array_column($rows, $column)));
        }

        return $totals;
    }

    /**
     * @param  Builder<PayrollRun>  $runQuery
     * @return Builder<PayrollRun>
     */
    private function filterRuns(Builder $runQuery): Builder
    {
        return $runQuery
            ->whereIn('payroll_runs.status', PayrollRun::POSTED_STATUSES)
            ->whereDate('payroll_runs.month_start', sprintf(self::MONTH_START_FORMAT, $this->year, $this->month));
    }
}
