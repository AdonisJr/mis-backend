<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** The bank file of a posted run: one row per bank-paid line, whether or not it is paid yet, so every download is the same file. */
class PayrollBankFileBuilder
{
    public const NOT_POSTED_MESSAGE = 'Only a posted or paid payroll run has a bank file.';

    public const NO_BANK_LINES_MESSAGE = 'No employee of this payroll run is paid by bank.';

    public const MISSING_ACCOUNT_MESSAGE_FORMAT = '%d employees paid by bank have no bank account number. Add them first.';

    public const HEADER_ROW = ['Account number', 'Account name', 'Amount'];

    public const FILE_NAME_FORMAT = '%s-bank-file.csv';

    private const FORMULA_PREFIXES = ['=', '+', '-', '@'];

    private const NEUTRALISING_PREFIX = "'";

    private const LINE_BREAK = "\n";

    private const QUOTE_TRIGGER_PATTERN = '/[",\r\n]/';

    public function __construct(private readonly PayrollRun $run) {}

    /** @return Collection<int, PayrollRunLine> */
    public function listBankLines(): Collection
    {
        return $this->run->lines()
            ->with('employee')
            ->where('payment_method', Employee::PAYMENT_METHOD_BANK)
            ->where('net_pay', '>', 0)
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id')
            ->get();
    }

    /** @param  Collection<int, PayrollRunLine>  $lines */
    public function assertExportable(Collection $lines): void
    {
        if (! in_array($this->run->status, PayrollRun::POSTED_STATUSES, true)) {
            throw ValidationException::withMessages(['status' => self::NOT_POSTED_MESSAGE]);
        }

        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['run' => self::NO_BANK_LINES_MESSAGE]);
        }

        $missingCount = $lines->filter(fn (PayrollRunLine $line) => blank($line->employee->bank_account_no))->count();

        if ($missingCount > 0) {
            throw ValidationException::withMessages(['run' => sprintf(self::MISSING_ACCOUNT_MESSAGE_FORMAT, $missingCount)]);
        }
    }

    /** @param  Collection<int, PayrollRunLine>  $lines */
    public function buildCsv(Collection $lines): string
    {
        $csvRows = $lines->map(fn (PayrollRunLine $line) => [$line->employee->bank_account_no, $line->last_name.', '.$line->first_name, $line->net_pay]);

        return collect([self::HEADER_ROW, ...$csvRows->all()])->map(fn (array $csvRow) => $this->formatRow($csvRow))->implode('');
    }

    // a cell is quoted only when it holds a separator, a quote or a line break, so the header reads as plain text
    /** @param  list<string|null>  $csvRow */
    private function formatRow(array $csvRow): string
    {
        $cells = array_map(fn (?string $cell) => $this->quoteCell($this->neutraliseCell((string) $cell)), $csvRow);

        return implode(',', $cells).self::LINE_BREAK;
    }

    private function quoteCell(string $cell): string
    {
        if (preg_match(self::QUOTE_TRIGGER_PATTERN, $cell) !== 1) {
            return $cell;
        }

        return '"'.str_replace('"', '""', $cell).'"';
    }

    // a spreadsheet runs a cell that starts with one of these as a formula
    private function neutraliseCell(string $cell): string
    {
        return in_array(substr($cell, 0, 1), self::FORMULA_PREFIXES, true) ? self::NEUTRALISING_PREFIX.$cell : $cell;
    }
}
