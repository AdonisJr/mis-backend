<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveType;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\TaxAnnualization;
use Brick\Math\BigDecimal;

/** The ledgers a year-end approval writes: the annualization result and the cash-converted leave. Runs inside the approval transaction, after the loans are locked. */
class PayrollYearEndSettlement
{
    public const CONVERSION_REASON = 'Converted to cash by final pay run %d';

    public function __construct(private readonly PayrollRun $run) {}

    public function settle(PayrollRunLine $line, PayrollLineDraft $draft): void
    {
        $this->storeAnnualization($line, $draft);
        $this->debitLeave($line, $draft);
    }

    // one row per employee and year: a re-annualization replaces it
    private function storeAnnualization(PayrollRunLine $line, PayrollLineDraft $draft): void
    {
        $figures = $draft->findAnnualization();

        if ($figures === null) {
            return;
        }

        $year = $this->run->findPurposeYear();
        $annualization = TaxAnnualization::where('employee_id', $line->employee_id)->where('year', $year)->first() ?? new TaxAnnualization;
        $annualization->forceFill(['employee_id' => $line->employee_id, 'year' => $year])->fill([
            ...$figures,
            'payroll_run_id' => $this->run->id,
            'payroll_run_line_id' => $line->id,
            'withholding_version_id' => $line->withholding_version_id,
        ])->save();
    }

    private function debitLeave(PayrollRunLine $line, PayrollLineDraft $draft): void
    {
        foreach ($draft->listLeaveConversions() as $conversion) {
            $ledger = new LeaveBalanceLedger(Employee::findOrFail($line->employee_id), LeaveType::findOrFail($conversion['leave_type_id']));
            $balance = $ledger->lockBalance($conversion['year']);
            $ledger->postEntry($balance, new LeaveBalanceEntry([
                'entry_type' => LeaveBalanceEntry::TYPE_CASH_CONVERSION,
                'entry_key' => LeaveBalanceEntry::KEY_CASH_CONVERSION,
                // a debit entry holds the days negative, like the leave request debit
                'amount' => (string) BigDecimal::of($conversion['days'])->negated(),
                'reason' => sprintf(self::CONVERSION_REASON, $this->run->id),
            ]));
        }
    }
}
