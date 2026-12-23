<?php

namespace Tests\Feature\Concerns;

use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployeeRecurringItem;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\PayrollRunAdjustment;
use App\Models\PostingMapping;
use Illuminate\Testing\TestResponse;

trait InteractsWithPayrollPosting
{
    use InteractsWithPayrollRuns;

    private const PAYMENTS_URL_FORMAT = self::PAYROLL_RUNS_URL.'/%d/payments';

    private const LINE_PAYMENTS_URL_FORMAT = self::PAYROLL_RUNS_URL.'/%d/line-payments';

    private const BANK_FILE_URL_FORMAT = self::PAYROLL_RUNS_URL.'/%d/bank-file';

    private const REMITTANCE_DUE_URL = '/api/mis/reports/remittance-due';

    private const UNPOSTED_EVENTS_URL = '/api/mis/unposted-events';

    private const JOURNAL_ENTRIES_URL = '/api/mis/journal-entries';

    private const PAY_DATE = '2030-09-13';

    private const PAYMENT_DATE = '2030-09-20';

    private const PAYMENT_KEYS = ['id', 'scope', 'payment_date', 'bank_account', 'bank_reference', 'line_count', 'amount', 'recorded_by', 'created_at'];

    private function approveViaApi(PayrollRun $run): TestResponse
    {
        return $this->actAsAdmin()->putJson(self::PAYROLL_RUNS_URL.'/'.$run->id.'/approve');
    }

    private function findRunEntry(PayrollRun $run): ?JournalEntry
    {
        return JournalEntry::originalsFor(JournalEntry::buildForSource($run))->first();
    }

    /** @return array<string, array{string, string}> account code => [debit, credit], by code */
    private function mapEntryByCode(JournalEntry $entry): array
    {
        $linesByCode = [];

        foreach ($entry->lines()->with('account')->get() as $line) {
            $linesByCode[$line->account->code] = [$line->debit, $line->credit];
        }

        ksort($linesByCode);

        return $linesByCode;
    }

    private function unmapPurpose(string $purpose): void
    {
        PostingMapping::where('purpose', $purpose)->delete();
    }

    // a monthly 30,000 employee who works the whole first fortnight of September 2030, so the run is E1
    private function createFullFortnightEmployee(array $employeeFields = []): Employee
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00', $employeeFields);
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));

        return $employee;
    }

    // the optional employee id gets the E10 adjustment of 300.00 before the compute
    private function createComputedRun(?int $adjustedEmployeeId = null): PayrollRun
    {
        $run = $this->createRegularRun($this->createPeriod());

        if ($adjustedEmployeeId !== null) {
            PayrollRunAdjustment::factory()->create(['payroll_run_id' => $run->id, 'employee_id' => $adjustedEmployeeId, 'pay_item_type_id' => $this->findType('OTHER_DEDUCTION')->id, 'amount' => '300.00']);
        }

        return $this->computeRun($run);
    }

    // the computed run of the first period, approved through the api so it posts
    private function createPostedRun(?int $adjustedEmployeeId = null): PayrollRun
    {
        $run = $this->createComputedRun($adjustedEmployeeId);
        $this->approveViaApi($run)->assertOk();

        return $run->refresh();
    }

    // E1: one monthly 30,000 employee, gross 15000.00, tax 687.45, net 14312.55
    private function createPostedE1Run(): PayrollRun
    {
        $this->createFullFortnightEmployee();

        return $this->createPostedRun();
    }

    // E10: a daily 500 employee with 4 present days, a cash advance of 1500 and an SSS loan of 1000 a period
    private function createIndebtedEmployee(): Employee
    {
        $employee = $this->createPaidEmployee('daily', '500.00');
        EmployeeRecurringItem::factory()->create(['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('CASH_ADVANCE')->id, 'amount' => '1500.00', 'start_date' => '2020-01-01']);
        EmployeeLoan::factory()->create(['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('SSS_LOAN')->id, 'principal' => '10000.00', 'amortization' => '1000.00', 'balance' => '10000.00', 'start_date' => '2020-01-01']);
        $this->logFullDays($employee, ['2030-09-02', '2030-09-03', '2030-09-04', '2030-09-05']);

        return $employee;
    }

    // E10 collects 1500.00, 300.00 and 200.00 and defers 800.00 of the loan: net 0.00
    private function createPostedE10Run(): PayrollRun
    {
        $employee = $this->createIndebtedEmployee();

        return $this->createPostedRun($employee->id);
    }

    /** @param  array<string, mixed>  $employeeFields */
    private function createBankEmployee(string $accountNo, array $employeeFields = []): Employee
    {
        return $this->createFullFortnightEmployee(['payment_method' => Employee::PAYMENT_METHOD_BANK, 'bank_name' => 'BDO', 'bank_account_no' => $accountNo, ...$employeeFields]);
    }

    /** @param  array<string, mixed>  $body */
    private function recordRunPayment(PayrollRun $run, array $body = []): TestResponse
    {
        return $this->actAsHr()->postJson(sprintf(self::PAYMENTS_URL_FORMAT, $run->id), ['payment_date' => self::PAYMENT_DATE, ...$body]);
    }

    /** @param  array<string, mixed>  $body */
    private function recordLinePayment(PayrollRun $run, array $lineIds, array $body = []): TestResponse
    {
        return $this->actAsHr()->postJson(sprintf(self::LINE_PAYMENTS_URL_FORMAT, $run->id), ['payment_date' => self::PAYMENT_DATE, 'line_ids' => $lineIds, ...$body]);
    }
}
