<?php

namespace App\Support;

use App\Models\PayrollPayslip;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use UnexpectedValueException;

/** One payslip page, built from the frozen line and items and the payslip snapshot; nothing is recomputed. */
class PayslipDataBuilder
{
    public const TOTALS_MISMATCH_FORMAT = 'Payslip items of payroll run line %d do not add up to its frozen totals.';

    private const EARNING_KINDS = [PayrollRunItem::KIND_EARNING, PayrollRunItem::KIND_ATTENDANCE];

    private const DEDUCTION_KINDS = [PayrollRunItem::KIND_EMPLOYEE_SHARE, PayrollRunItem::KIND_TAX, PayrollRunItem::KIND_DEDUCTION];

    private const THOUSANDS_PATTERN = '/\B(?=(\d{3})+(?!\d))/';

    public function __construct(private readonly PayrollPayslip $payslip) {}

    // string operations only: the amount is already a 2-decimal string and never passes through a float
    public static function formatDisplayAmount(string $amount): string
    {
        $sign = str_starts_with($amount, '-') ? '-' : '';
        [$whole, $fraction] = array_pad(explode('.', ltrim($amount, '-'), 2), 2, null);
        $groupedWhole = preg_replace(self::THOUSANDS_PATTERN, ',', $whole);

        return $sign.$groupedWhole.($fraction === null ? '' : '.'.$fraction);
    }

    /** @return array<string, mixed> */
    public function build(): array
    {
        $line = $this->payslip->line;
        $snapshot = $this->payslip->snapshot;
        $totalDeductions = BigDecimal::of($line->employee_shares)->plus($line->withholding_tax)->plus($line->deductions);
        $payslipData = [
            'school_name' => config('payroll.school_name'),
            'payroll_run' => $this->describeRun($line),
            'employee' => $this->describeEmployee($line),
            'earnings' => $this->listEarnings($line),
            'gross_pay' => AssessmentCalculator::formatMoney(BigDecimal::of($line->gross_pay)),
            'deductions' => $this->listDeductions($line),
            'total_deductions' => AssessmentCalculator::formatMoney($totalDeductions),
            'net_pay' => AssessmentCalculator::formatMoney(BigDecimal::of($line->net_pay)),
            'deferred' => AssessmentCalculator::formatMoney(BigDecimal::of($line->deferred)),
            'year_to_date' => $snapshot['year_to_date'],
            'leave_balances' => $snapshot['leave_balances'],
        ];
        $this->assertTotalsMatch($payslipData);

        return $payslipData;
    }

    /** @return array<string, mixed> */
    private function describeRun(PayrollRunLine $line): array
    {
        $run = $line->run;

        return [
            'run_number' => $run->run_number,
            'type' => $run->type,
            'pay_date' => $run->pay_date->toDateString(),
            'period_start' => $run->payPeriod?->start_date->toDateString(),
            'period_end' => $run->payPeriod?->end_date->toDateString(),
        ];
    }

    /** @return array<string, mixed> */
    private function describeEmployee(PayrollRunLine $line): array
    {
        return [
            'employee_no' => $line->employee_no,
            'name' => $line->last_name.', '.$line->first_name,
            'department' => $line->department_name,
            'position' => $this->payslip->snapshot['position_title'],
            'pay_basis' => $line->pay_basis,
            'rate' => $line->rate,
        ];
    }

    /** @return list<array{name: string, amount: string}> */
    private function listEarnings(PayrollRunLine $line): array
    {
        return $this->listPrintedItems($line, self::EARNING_KINDS)
            ->map(fn (PayrollRunItem $item) => [
                'name' => $item->name,
                'amount' => $item->kind === PayrollRunItem::KIND_ATTENDANCE ? AssessmentCalculator::formatMoney(BigDecimal::of($item->amount)->negated()) : $item->amount,
            ])
            ->values()
            ->all();
    }

    /** @return list<array{name: string, amount: string, remaining_balance: string|null}> */
    private function listDeductions(PayrollRunLine $line): array
    {
        $loanBalances = $this->payslip->snapshot['loan_balances'];

        return $this->listPrintedItems($line, self::DEDUCTION_KINDS)
            ->map(fn (PayrollRunItem $item) => [
                'name' => $item->name,
                'amount' => $item->amount,
                'remaining_balance' => $item->employee_loan_id === null ? null : ($loanBalances[$item->employee_loan_id] ?? null),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $kinds
     * @return Collection<int, PayrollRunItem>
     */
    private function listPrintedItems(PayrollRunLine $line, array $kinds): Collection
    {
        return $line->items->filter(fn (PayrollRunItem $item) => in_array($item->kind, $kinds, true) && ! BigDecimal::of($item->amount)->isZero());
    }

    /** @param array<string, mixed> $payslipData */
    private function assertTotalsMatch(array $payslipData): void
    {
        $earningsTotal = $this->sumAmounts($payslipData['earnings']);
        $deductionsTotal = $this->sumAmounts($payslipData['deductions']);
        $isMatching = $earningsTotal->isEqualTo($payslipData['gross_pay'])
            && $deductionsTotal->isEqualTo($payslipData['total_deductions'])
            && BigDecimal::of($payslipData['gross_pay'])->minus($payslipData['total_deductions'])->isEqualTo($payslipData['net_pay']);

        if (! $isMatching) {
            throw new UnexpectedValueException(sprintf(self::TOTALS_MISMATCH_FORMAT, $this->payslip->payroll_run_line_id));
        }
    }

    /** @param list<array{amount: string}> $rows */
    private function sumAmounts(array $rows): BigDecimal
    {
        return array_reduce($rows, fn (BigDecimal $sum, array $row) => $sum->plus($row['amount']), BigDecimal::zero());
    }
}
