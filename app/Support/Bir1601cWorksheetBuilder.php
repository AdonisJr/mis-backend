<?php

namespace App\Support;

/** The monthly BIR 1601-C worksheet: the compensation split and the tax to remit over the month's posted runs. Totals only; no employee rows. */
class Bir1601cWorksheetBuilder
{
    public function __construct(private readonly PayrollMonthSource $source) {}

    /** @return array<string, mixed> */
    public function build(): array
    {
        $lines = $this->source->loadLines();
        $breakdown = (new PayrollCompensationBreakdown)->addLines($lines);
        $taxWithheld = $breakdown->sumTaxWithheld();
        $adjustments = $breakdown->sumTaxRefunds()->negated();

        return [
            ...$this->source->describeHeader(),
            'employee_count' => $this->source->loadEmployees()->count(),
            'compensation' => $breakdown->describe(),
            'tax_withheld' => AccountBalanceCalculator::formatAmount($taxWithheld),
            'adjustments' => AccountBalanceCalculator::formatAmount($adjustments),
            'tax_to_remit' => AccountBalanceCalculator::formatAmount($taxWithheld->plus($adjustments)),
            'tie_out' => (new PayrollLedgerTieOut($this->source->listRunIds(), $lines))->build(),
        ];
    }
}
