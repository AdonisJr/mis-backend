<?php

namespace Tests\Feature\Concerns;

use App\Models\Account;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\EmployerProfile;
use App\Models\PayItemType;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use App\Models\PreviousEmployerIncome;
use App\Models\StatutoryTableVersion;
use App\Models\TaxAnnualization;
use App\Models\User;
use App\Support\BillingPosting;
use App\Support\PayrollRunPosting;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

trait InteractsWithGovernmentReports
{
    use InteractsWithPayrollPosting;

    private const REPORTS_URL = '/api/mis/reports';

    private const SSS_LIST_URL = self::REPORTS_URL.'/sss-contribution-list';

    private const PHILHEALTH_URL = self::REPORTS_URL.'/philhealth-remittance';

    private const PAGIBIG_URL = self::REPORTS_URL.'/pagibig-contributions';

    private const LOAN_URL = self::REPORTS_URL.'/loan-remittance';

    private const BIR_1601C_URL = self::REPORTS_URL.'/bir-1601c';

    private const BIR_2316_URL = self::REPORTS_URL.'/bir-2316';

    private const ALPHALIST_URL = self::REPORTS_URL.'/alphalist';

    private const EMPLOYER_PROFILE_URL = '/api/mis/employer-profile';

    private const MARCH_QUERY = '?year=2091&month=3';

    private const MONTHLY_URLS = [self::SSS_LIST_URL, self::PHILHEALTH_URL, self::PAGIBIG_URL, self::LOAN_URL, self::BIR_1601C_URL];

    private const TIE_OUT_ROW_KEYS = ['key', 'label', 'accounts', 'report_total', 'ledger_total', 'difference', 'is_mapped'];

    private const EMPLOYEE_BLOCK_KEYS = ['id', 'employee_no', 'last_name', 'first_name', 'middle_name', 'suffix', 'birth_date'];

    private function setUpGovernmentReports(): void
    {
        $this->setUpTimekeeping();
    }

    private function findAccountId(string $code): int
    {
        return (int) Account::where('code', $code)->value('id');
    }

    private function findVersionId(string $agency): int
    {
        return StatutoryTableVersion::where('agency', $agency)->value('id') ?? StatutoryTableVersion::factory()->forAgency($agency)->create()->id;
    }

    /** @param array<string, mixed> $itemFields */
    private function addItem(PayrollRunLine $line, array $itemFields): PayrollRunItem
    {
        $code = $itemFields['code'];
        $accountCode = $itemFields['account_code'] ?? null;
        unset($itemFields['account_code']);

        return PayrollRunItem::factory()->create([
            'payroll_run_line_id' => $line->id,
            'kind' => PayrollRunItem::KIND_EARNING,
            'name' => $code,
            'taxable' => 'yes',
            ...($accountCode === null ? [] : ['account_id' => $this->findAccountId($accountCode)]),
            ...$itemFields,
        ]);
    }

    private function addBasic(PayrollRunLine $line, string $amount): PayrollRunItem
    {
        return $this->addItem($line, [
            'code' => 'BASIC', 'amount' => $amount, 'account_code' => '5010',
            'is_thirteenth_month_basic' => true, 'is_sss_base' => true, 'is_philhealth_base' => true, 'is_pagibig_base' => true,
        ]);
    }

    private function addShare(PayrollRunLine $line, string $code, string $amount): PayrollRunItem
    {
        $agency = str_starts_with($code, 'SSS') ? 'sss' : (str_starts_with($code, 'PHILHEALTH') ? 'philhealth' : 'pagibig');
        $isEmployee = in_array($code, ['SSS_EE', 'SSS_MPF_EE', 'PHILHEALTH_EE', 'PAGIBIG_EE'], true);

        return $this->addItem($line, [
            'kind' => $isEmployee ? PayrollRunItem::KIND_EMPLOYEE_SHARE : PayrollRunItem::KIND_EMPLOYER_SHARE,
            'source' => PayrollRunItem::SOURCE_STATUTORY,
            'code' => $code,
            'amount' => $amount,
            'taxable' => null,
            'statutory_table_version_id' => $this->findVersionId($agency),
        ]);
    }

    private function addTax(PayrollRunLine $line, string $amount): PayrollRunItem
    {
        return $this->addItem($line, ['kind' => PayrollRunItem::KIND_TAX, 'source' => PayrollRunItem::SOURCE_STATUTORY, 'code' => 'WITHHOLDING_TAX', 'amount' => $amount, 'taxable' => null]);
    }

    private function createLoan(Employee $employee, string $typeCode, string $balance): EmployeeLoan
    {
        return EmployeeLoan::factory()->create([
            'employee_id' => $employee->id,
            'pay_item_type_id' => PayItemType::findByCode($typeCode)->id,
            'principal' => $balance,
            'balance' => $balance,
            'amortization' => '1000.00',
            'start_date' => '2091-01-01',
        ]);
    }

    /** @param array<string, mixed> $itemFields */
    private function addLoanItem(PayrollRunLine $line, EmployeeLoan $loan, array $itemFields): PayrollRunItem
    {
        return $this->addItem($line, [
            'kind' => PayrollRunItem::KIND_DEDUCTION,
            'source' => PayrollRunItem::SOURCE_LOAN,
            'code' => $loan->payItemType->code,
            'pay_item_type_id' => $loan->pay_item_type_id,
            'employee_loan_id' => $loan->id,
            'account_code' => '2120',
            'taxable' => 'no',
            ...$itemFields,
        ]);
    }

    /**
     * Fixture W1: March 2091, one run posted through PayrollRunPosting. The extra items go on line A.
     *
     * @param  list<array<string, mixed>>  $extraItemsForA
     * @param  array<string, mixed>  $loanItemFieldsForA  overrides of the 1000.00 SSS loan item
     */
    private function createMarchFixture(array $extraItemsForA = [], array $loanItemFieldsForA = []): PayrollRun
    {
        $run = PayrollRun::factory()->approved()->create(['month_start' => '2091-03-01', 'pay_date' => '2091-03-31']);
        $employeeA = Employee::factory()->withSensitiveIds()->create(['last_name' => 'Alpha', 'first_name' => 'Ana']);
        $employeeB = Employee::factory()->create([
            'last_name' => 'Bravo', 'first_name' => 'Ben',
            'tin' => '900-000-002', 'sss_no' => '90-0000002-0', 'philhealth_no' => '90-000000002-0', 'pagibig_mid' => '9000-0000-0002',
        ]);
        $lineA = PayrollRunLine::factory()->create([
            'payroll_run_id' => $run->id, 'employee_id' => $employeeA->id, 'taxable_pay' => '23947.50',
            'sss_version_id' => $this->findVersionId('sss'),
        ]);
        $lineB = PayrollRunLine::factory()->create([
            'payroll_run_id' => $run->id, 'employee_id' => $employeeB->id, 'taxable_pay' => '0.00',
            'is_minimum_wage_earner' => true, 'sss_version_id' => $this->findVersionId('sss'),
        ]);

        $this->fillLineA($lineA, $employeeA, $loanItemFieldsForA);
        $this->fillLineB($lineB, $employeeB);

        foreach ($extraItemsForA as $extraItem) {
            $this->addItem($lineA, $extraItem);
        }

        $this->settleNetPay($lineA);
        $this->settleNetPay($lineB);

        $this->assertTrue(DB::transaction(fn () => (new PayrollRunPosting(new BillingPosting(User::factory()->admin()->create())))->post($run)));

        return $run->refresh();
    }

    /** @param array<string, mixed> $loanItemFields */
    private function fillLineA(PayrollRunLine $line, Employee $employee, array $loanItemFields): void
    {
        $this->addBasic($line, '26100.00');
        $this->addItem($line, ['code' => 'RICE', 'amount' => '1500.00', 'account_code' => '5020', 'taxable' => 'de_minimis']);

        foreach (['SSS_EE' => '1000.00', 'SSS_MPF_EE' => '300.00', 'SSS_ER' => '2000.00', 'SSS_MPF_ER' => '600.00', 'SSS_EC' => '30.00', 'PHILHEALTH_EE' => '652.50', 'PHILHEALTH_ER' => '652.50', 'PAGIBIG_EE' => '200.00', 'PAGIBIG_ER' => '200.00'] as $code => $amount) {
            $this->addShare($line, $code, $amount);
        }

        $this->addTax($line, '1500.00');
        $this->addLoanItem($line, $this->createLoan($employee, 'SSS_LOAN', '10000.00'), ['amount' => '1000.00', ...$loanItemFields]);
    }

    // net pay = earnings less attendance, employee shares, tax and the deducted amounts; a deferred part is never paid out or posted
    private function settleNetPay(PayrollRunLine $line): void
    {
        $netPay = BigDecimal::zero();

        foreach ($line->items()->get() as $item) {
            $netPay = $item->kind === PayrollRunItem::KIND_EARNING ? $netPay->plus($item->amount) : $netPay;
            $netPay = in_array($item->kind, [PayrollRunItem::KIND_ATTENDANCE, PayrollRunItem::KIND_DEDUCTION, PayrollRunItem::KIND_EMPLOYEE_SHARE, PayrollRunItem::KIND_TAX], true) ? $netPay->minus($item->amount) : $netPay;
        }

        $line->forceFill(['net_pay' => (string) $netPay->toScale(2)])->save();
    }

    private function fillLineB(PayrollRunLine $line, Employee $employee): void
    {
        $this->addBasic($line, '12000.00');
        $this->addItem($line, ['code' => 'OVERTIME', 'amount' => '500.00', 'account_code' => '5010']);

        foreach (['SSS_EE' => '600.00', 'SSS_ER' => '1200.00', 'SSS_EC' => '10.00', 'PHILHEALTH_EE' => '300.00', 'PHILHEALTH_ER' => '300.00', 'PAGIBIG_EE' => '200.00', 'PAGIBIG_ER' => '200.00'] as $code => $amount) {
            $this->addShare($line, $code, $amount);
        }

        $this->addLoanItem($line, $this->createLoan($employee, 'PAGIBIG_LOAN', '10000.00'), ['amount' => '500.00']);
    }

    /**
     * A posted line of a tax year; pay_date, data_through and is_final_pay describe its run, every other key the line.
     *
     * @param  array<string, mixed>  $lineFields
     */
    private function createTaxYearLine(Employee $employee, array $lineFields): PayrollRunLine
    {
        $payDate = $lineFields['pay_date'];
        $dataThrough = $lineFields['data_through'] ?? null;
        $isFinalPay = $lineFields['is_final_pay'] ?? false;
        unset($lineFields['pay_date'], $lineFields['data_through'], $lineFields['is_final_pay']);
        $runFactory = $isFinalPay ? PayrollRun::factory()->finalPay()->posted() : PayrollRun::factory()->posted();
        $run = $runFactory->create(['pay_date' => $payDate, 'month_start' => substr($payDate, 0, 8).'01', 'data_through' => $dataThrough]);

        return PayrollRunLine::factory()->create([...$lineFields, 'payroll_run_id' => $run->id, 'employee_id' => $employee->id]);
    }

    // a posted 2091 line with one BASIC item
    private function createBasicYearLine(Employee $employee, string $payDate, string $amount, array $lineFields = []): PayrollRunLine
    {
        $line = $this->createTaxYearLine($employee, ['pay_date' => $payDate, 'taxable_pay' => $amount, ...$lineFields]);
        $this->addItem($line, ['code' => 'BASIC', 'amount' => $amount, 'account_code' => '5010']);

        return $line;
    }

    /**
     * Fixture W2: tax year 2091 for F (previous employer and annualization), D (minimum wage, hired in March) and I (final pay paid in 2092).
     *
     * @return array<string, Employee> keyed by the fixture letter
     */
    private function createTaxYearFixture(): array
    {
        $foxtrot = Employee::factory()->withSensitiveIds()->create(['last_name' => 'Foxtrot', 'first_name' => 'Fay', 'address' => '9 Fox Road']);

        foreach (['2091-01-31', '2091-02-28'] as $payDate) {
            $line = $this->createTaxYearLine($foxtrot, ['pay_date' => $payDate, 'taxable_pay' => '29000.00']);
            $this->addBasic($line, '30000.00');
            $this->addShare($line, 'SSS_EE', '1000.00');
            $this->addTax($line, '1200.00');
        }

        PreviousEmployerIncome::factory()->create([
            'employee_id' => $foxtrot->id, 'year' => 2091, 'employer_name' => 'Prior School Inc.', 'employer_tin' => '123-456-789-000',
            'taxable_compensation' => '150000.00', 'non_taxable_compensation' => '10000.00', 'tax_withheld' => '7500.00',
        ]);
        TaxAnnualization::factory()->create([
            'employee_id' => $foxtrot->id, 'year' => 2091, 'annual_taxable_compensation' => '208000.00', 'annual_tax_due' => '0.00',
            'total_tax_withheld' => '9900.00', 'additional_tax' => '0.00', 'tax_refund' => '9900.00',
        ]);

        return ['F' => $foxtrot, 'D' => $this->createMinimumWageHire(), 'I' => $this->createFinalPayEmployee()];
    }

    private function createMinimumWageHire(): Employee
    {
        $delta = Employee::factory()->create(['last_name' => 'Delta', 'first_name' => 'Dan', 'hire_date' => '2091-03-01', 'is_minimum_wage_earner' => true]);
        $marchLine = $this->createTaxYearLine($delta, ['pay_date' => '2091-03-31', 'taxable_pay' => '0.00', 'is_minimum_wage_earner' => true]);
        $this->addBasic($marchLine, '12000.00');
        $this->addItem($marchLine, ['code' => 'OVERTIME', 'amount' => '500.00', 'account_code' => '5010']);
        $this->addShare($marchLine, 'SSS_EE', '600.00');
        $aprilLine = $this->createTaxYearLine($delta, ['pay_date' => '2091-04-30', 'taxable_pay' => '0.00', 'is_minimum_wage_earner' => true]);
        $this->addBasic($aprilLine, '12000.00');
        $this->addShare($aprilLine, 'SSS_EE', '600.00');

        return $delta;
    }

    // separated on 2091-11-30, paid in January 2092 through a final pay run dated for the separation
    private function createFinalPayEmployee(): Employee
    {
        $india = Employee::factory()->separated()->create(['last_name' => 'India', 'first_name' => 'Ida', 'separation_date' => '2091-11-30']);
        $line = $this->createTaxYearLine($india, ['pay_date' => '2092-01-10', 'data_through' => '2091-11-30', 'is_final_pay' => true, 'taxable_pay' => '0.00']);
        $this->addItem($line, ['code' => 'THIRTEENTH_MONTH', 'amount' => '5000.00', 'account_code' => '5010', 'taxable' => 'no']);

        return $india;
    }

    /**
     * The alphalist-only employees: separation edges, a mixed minimum wage year and two mid-year hires.
     *
     * @return array<string, Employee> keyed by the fixture letter
     */
    private function createAlphalistExtras(): array
    {
        $employees = [
            'C' => Employee::factory()->separated()->create(['last_name' => 'Charlie', 'separation_date' => '2091-06-30']),
            'G' => Employee::factory()->separated()->create(['last_name' => 'Golf', 'separation_date' => '2091-12-31']),
            'J' => Employee::factory()->separated()->create(['last_name' => 'Juliet', 'separation_date' => '2091-01-01']),
            'E' => Employee::factory()->create(['last_name' => 'Echo']),
            'H' => Employee::factory()->separated()->create(['last_name' => 'Hotel', 'separation_date' => '2092-01-01']),
            'K' => Employee::factory()->separated()->create(['last_name' => 'Kilo', 'separation_date' => '2090-12-31']),
            'M' => Employee::factory()->create(['last_name' => 'Mike', 'hire_date' => '2091-06-01']),
            'N' => Employee::factory()->create(['last_name' => 'November', 'hire_date' => '2091-06-01']),
        ];
        $minimumWage = ['is_minimum_wage_earner' => true];

        $this->createBasicYearLine($employees['C'], '2091-06-30', '1000.00');
        $this->createBasicYearLine($employees['G'], '2091-06-30', '1000.00', $minimumWage);
        $this->createBasicYearLine($employees['G'], '2091-12-31', '1000.00', $minimumWage);
        $this->createBasicYearLine($employees['J'], '2091-01-31', '1000.00');
        $this->createBasicYearLine($employees['E'], '2091-05-31', '1000.00', $minimumWage);
        $this->createBasicYearLine($employees['E'], '2091-06-30', '1000.00');
        $this->createBasicYearLine($employees['H'], '2091-12-15', '1000.00');
        $this->createBasicYearLine($employees['K'], '2091-01-10', '1000.00');
        $this->createBasicYearLine($employees['M'], '2091-06-30', '30000.00');
        $this->createBasicYearLine($employees['N'], '2091-06-30', '30000.00');
        PreviousEmployerIncome::factory()->create(['employee_id' => $employees['M']->id, 'year' => 2091]);

        return $employees;
    }

    private function fillEmployerProfile(): EmployerProfile
    {
        $profile = EmployerProfile::findCurrent();
        $profile->fill(EmployerProfile::factory()->raw())->save();

        return $profile;
    }

    /** @return list<string> */
    private function listMonthlyUrls(): array
    {
        return self::MONTHLY_URLS;
    }
}
