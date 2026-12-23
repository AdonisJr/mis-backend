<?php

namespace Tests\Feature\Concerns;

use App\Jobs\GeneratePayslipPdfs;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\PayPeriod;
use App\Models\PayrollPayslip;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use App\Models\Position;

trait InteractsWithPayslips
{
    use InteractsWithPayrollPosting;

    private const PAYSLIPS_URL_FORMAT = self::PAYROLL_RUNS_URL.'/%d/payslips';

    private const PAYSLIP_GENERATE_URL_FORMAT = self::PAYROLL_RUNS_URL.'/%d/payslips/generate';

    private const PAYSLIP_BATCH_URL_FORMAT = self::PAYROLL_RUNS_URL.'/%d/payslips/file';

    private const PAYSLIP_FILE_URL_FORMAT = self::HR_URL.'/payslips/%d/file';

    private const PAYSLIP_EMAILS_URL_FORMAT = self::PAYROLL_RUNS_URL.'/%d/payslip-emails';

    private const PAYSLIP_RESEND_URL_FORMAT = self::HR_URL.'/payslips/%d/resend';

    private const EMPLOYEE_PAYSLIPS_URL_FORMAT = self::HR_EMPLOYEES_URL.'/%d/payslips';

    private const F1_PAY_DATE = '2091-02-13';

    private const F1_EMAIL = 'payslip.employee@school.test';

    private const F1_NET_PAY = '11542.50';

    private const PAYSLIP_ROW_KEYS = [
        'line_id', 'payslip_id', 'employee', 'net_pay', 'is_generated', 'generated_at', 'file_name', 'generation_error', 'delivery_status', 'delivery_reason',
        'queued_at', 'sent_at', 'attempt_count', 'can_download', 'can_resend',
    ];

    private const EMPLOYEE_PAYSLIP_KEYS = ['id', 'line_id', 'payroll_run', 'net_pay', 'is_generated', 'generated_at', 'file_name', 'delivery_status', 'sent_at', 'can_download'];

    private const DTO_KEYS = [
        'school_name', 'payroll_run', 'employee', 'earnings', 'gross_pay', 'deductions', 'total_deductions', 'net_pay', 'deferred', 'year_to_date', 'leave_balances',
    ];

    // Dela Cruz, Juan with a birth date and an email, so the payslip can be emailed
    /** @param  array<string, mixed>  $employeeFields */
    private function createEmailableEmployee(array $employeeFields = []): Employee
    {
        return Employee::factory()->create([
            'employee_no' => 'EMP-0123',
            'last_name' => 'Dela Cruz',
            'first_name' => 'Juan',
            'birth_date' => '1990-07-04',
            'personal_email' => self::F1_EMAIL,
            ...$employeeFields,
        ]);
    }

    // a regular run of one fortnight, paid 2091-02-13, in the given factory state (draft when the state is empty)
    private function createPayslipRun(string $runState = 'posted'): PayrollRun
    {
        $period = PayPeriod::factory()->create(['start_date' => '2091-02-01', 'end_date' => '2091-02-15', 'pay_date' => self::F1_PAY_DATE]);
        $runFactory = PayrollRun::factory()->regular($period);

        return ($runState === '' ? $runFactory : $runFactory->{$runState}())->create(['employee_count' => 1]);
    }

    // the F1 line: gross 14880.00, shares 1325.00, tax 1012.50, deductions 1000.00, net 11542.50, on a loan of 8000.00
    private function createPayslipLine(PayrollRun $run, Employee $employee): PayrollRunLine
    {
        $line = PayrollRunLine::factory()->create([
            'payroll_run_id' => $run->id,
            'employee_id' => $employee->id,
            'employee_no' => $employee->employee_no,
            'last_name' => $employee->last_name,
            'first_name' => $employee->first_name,
            'department_name' => 'Registrar Office',
            'pay_basis' => 'monthly',
            'rate' => '30000.00',
            'gross_pay' => '14880.00',
            'employee_shares' => '1325.00',
            'withholding_tax' => '1012.50',
            'deductions' => '1000.00',
            'net_pay' => self::F1_NET_PAY,
            'employer_shares' => '1500.00',
        ]);
        $loan = EmployeeLoan::factory()->create(['employee_id' => $employee->id, 'balance' => '8000.00']);
        $items = [
            [PayrollRunItem::KIND_EARNING, 'BASIC', 'Basic Pay', '15000.00'],
            [PayrollRunItem::KIND_ATTENDANCE, 'TARDINESS', 'Tardiness', '120.00'],
            [PayrollRunItem::KIND_EMPLOYEE_SHARE, 'SSS_EE', 'SSS Employee Share', '750.00'],
            [PayrollRunItem::KIND_EMPLOYEE_SHARE, 'PHIC_EE', 'PhilHealth Employee Share', '375.00'],
            [PayrollRunItem::KIND_EMPLOYEE_SHARE, 'HDMF_EE', 'Pag-IBIG Employee Share', '200.00'],
            [PayrollRunItem::KIND_TAX, 'WTAX', 'Withholding Tax', '1012.50'],
            [PayrollRunItem::KIND_DEDUCTION, 'SSS_LOAN', 'SSS Loan', '1000.00'],
            [PayrollRunItem::KIND_EMPLOYER_SHARE, 'SSS_ER', 'SSS Employer Share', '1500.00'],
            [PayrollRunItem::KIND_DEDUCTION, 'OTHER_DEDUCTION', 'Other Deduction', '0.00'],
        ];

        foreach ($items as [$kind, $code, $name, $amount]) {
            $itemFactory = PayrollRunItem::factory();
            $code === 'SSS_LOAN' && $itemFactory = $itemFactory->loan($loan);
            $itemFactory->create(['payroll_run_line_id' => $line->id, 'kind' => $kind, 'code' => $code, 'name' => $name, 'amount' => $amount]);
        }

        return $line->refresh();
    }

    private int $f1RunCount = 0;

    // the F1 run: a posted run with one emailable employee and the F1 line
    private function createF1Run(string $runState = 'posted'): PayrollRun
    {
        $run = $this->createPayslipRun($runState);
        // only the first F1 run of a test is EMP-0123; later ones take a fresh number
        $employeeNo = $this->f1RunCount++ === 0 ? 'EMP-0123' : fake()->unique()->numerify('EMP-8###');
        $this->createPayslipLine($run, $this->createEmailableEmployee(['employee_no' => $employeeNo, 'position_id' => Position::factory()->create(['title' => self::POSITION_TITLE])->id]));

        return $run;
    }

    private function generatePayslips(PayrollRun $run): void
    {
        (new GeneratePayslipPdfs($run->id))->handle();
    }

    // a generated, never emailed payslip for a new employee in the run
    /** @param  array<string, mixed>  $employeeFields */
    private function createGeneratedPayslip(PayrollRun $run, array $employeeFields = []): PayrollPayslip
    {
        $employee = $this->createEmailableEmployee([
            'employee_no' => fake()->unique()->numerify('EMP-9###'),
            'last_name' => fake()->unique()->lastName(),
            ...$employeeFields,
        ]);
        $line = $this->createPayslipLine($run, $employee);
        $this->generatePayslips($run);

        return $line->refresh()->payslip;
    }
}
