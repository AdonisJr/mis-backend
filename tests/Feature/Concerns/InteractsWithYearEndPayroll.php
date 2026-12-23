<?php

namespace Tests\Feature\Concerns;

use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\PayrollRunLine;
use App\Models\User;
use Illuminate\Testing\TestResponse;

trait InteractsWithYearEndPayroll
{
    use InteractsWithPayrollPosting;

    private const THIRTEENTH_MONTH_URL = self::HR_URL.'/thirteenth-month';

    private const THIRTEENTH_MONTH_RUNS_URL = self::HR_URL.'/thirteenth-month-runs';

    private const ANNUALIZATION_URL = self::HR_URL.'/annualization';

    private const ANNUALIZATION_RUNS_URL = self::HR_URL.'/annualization-runs';

    private const TAX_ANNUALIZATIONS_URL = self::HR_URL.'/tax-annualizations';

    private const PREVIOUS_INCOMES_URL = self::HR_URL.'/previous-employer-incomes';

    private const CEILINGS_URL = self::HR_URL.'/tax-exemption-ceilings';

    private const EMPLOYEES_URL = self::HR_URL.'/employees';

    private const YEAR = 2091;

    private const BASIC_FLAGGED_CODES = ['BASIC', 'ABSENCES', 'TARDINESS'];

    private const THIRTEENTH_MONTH_FIGURE_KEYS = [
        'employee', 'hire_date', 'is_eligible', 'basic_pay', 'basic_deductions', 'thirteenth_month_basic', 'entitlement',
        'paid_to_date', 'exempt_paid_to_date', 'due', 'exempt', 'taxable',
    ];

    private const ANNUALIZATION_ROW_KEYS = [
        'employee', 'present_taxable_compensation', 'present_tax_withheld', 'previous_taxable_compensation', 'previous_tax_withheld',
        'annual_taxable_compensation', 'annual_tax_due', 'total_tax_withheld', 'additional_tax', 'tax_refund', 'has_previous_employer', 'has_open_runs', 'stored',
    ];

    private const EMPLOYEE_BRIEF_KEYS = ['id', 'employee_no', 'last_name', 'first_name', 'department'];

    private const PREVIOUS_INCOME_KEYS = [
        'id', 'employee_id', 'year', 'employer_name', 'employer_tin', 'taxable_compensation', 'non_taxable_compensation', 'tax_withheld',
        'created_by', 'updated_by', 'created_at', 'updated_at',
    ];

    private const CEILING_KEYS = ['id', 'key', 'amount', 'effective_from', 'is_in_force', 'created_by', 'created_at'];

    private const PAGE_META_KEYS = ['current_page', 'last_page', 'per_page', 'total'];

    // a line of an approved run paid on the date, the way the year's earlier runs are in the database
    /** @param array<string, mixed> $lineFields must hold pay_date */
    private function createLockedYearLine(Employee $employee, array $lineFields): PayrollRunLine
    {
        $payDate = $lineFields['pay_date'];
        unset($lineFields['pay_date']);
        $run = PayrollRun::factory()->approved()->create(['pay_date' => $payDate, 'month_start' => substr($payDate, 0, 8).'01']);

        return PayrollRunLine::factory()->create([...$lineFields, 'payroll_run_id' => $run->id, 'employee_id' => $employee->id]);
    }

    private function addBasicItems(PayrollRunLine $line, string $amount): PayrollRunItem
    {
        return PayrollRunItem::factory()->create([
            'payroll_run_line_id' => $line->id, 'code' => 'BASIC', 'name' => 'Basic pay', 'amount' => $amount, 'is_thirteenth_month_basic' => true,
        ]);
    }

    private function addFlaggedAttendanceItem(PayrollRunLine $line, string $code, string $amount): PayrollRunItem
    {
        return PayrollRunItem::factory()->create([
            'payroll_run_line_id' => $line->id, 'code' => $code, 'name' => $code, 'kind' => PayrollRunItem::KIND_ATTENDANCE, 'amount' => $amount, 'is_thirteenth_month_basic' => true,
        ]);
    }

    private function addUnflaggedEarning(PayrollRunLine $line, string $code, string $amount): PayrollRunItem
    {
        return PayrollRunItem::factory()->create(['payroll_run_line_id' => $line->id, 'code' => $code, 'name' => $code, 'amount' => $amount]);
    }

    // the year of example 19 on one line: basic 313200.00, absences 3600.00, tardiness 225.00 and unflagged pay
    private function createExample19Year(Employee $employee): PayrollRunLine
    {
        $line = $this->createLockedYearLine($employee, ['pay_date' => '2091-06-30']);
        $this->addBasicItems($line, '313200.00');
        $this->addFlaggedAttendanceItem($line, 'ABSENCES', '3600.00');
        $this->addFlaggedAttendanceItem($line, 'TARDINESS', '225.00');
        $this->addUnflaggedEarning($line, 'OVERTIME', '2000.00');
        $this->addUnflaggedEarning($line, 'RICE', '1500.00');

        return $line;
    }

    // an active employee on the seeded schedules with a monthly rate and the hire date of the test
    private function createYearEndEmployee(array $employeeFields = []): Employee
    {
        return $this->createPaidEmployee('monthly', '26100.00', ['hire_date' => '2020-01-06', ...$employeeFields]);
    }

    private function createSeparatedEmployee(string $separationDate = '2091-06-30'): Employee
    {
        $employee = $this->createYearEndEmployee();
        $employee->forceFill(['employment_status' => Employee::STATUS_SEPARATED, 'separation_date' => $separationDate, 'separation_reason' => 'Resigned'])->save();

        return $employee;
    }

    /** @param list<int> $employeeIds */
    private function createThirteenthMonthRun(array $employeeIds, ?int $percent = null, string $payDate = '2091-12-15'): TestResponse
    {
        return $this->actAsHr()->postJson(self::THIRTEENTH_MONTH_RUNS_URL, ['pay_date' => $payDate, 'percent' => $percent, 'employee_ids' => $employeeIds]);
    }

    /** @param list<int> $employeeIds */
    private function createAnnualizationRun(array $employeeIds, string $payDate = '2091-12-31'): TestResponse
    {
        return $this->actAsHr()->postJson(self::ANNUALIZATION_RUNS_URL, ['pay_date' => $payDate, 'employee_ids' => $employeeIds]);
    }

    private function computeViaApi(int $runId): TestResponse
    {
        return $this->actAsHr()->putJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/compute');
    }

    private function approveRunViaApi(int $runId): TestResponse
    {
        return $this->actAsAdmin()->putJson(self::PAYROLL_RUNS_URL.'/'.$runId.'/approve');
    }

    private function readLastAuditFields(string $action): array
    {
        return EmployeeAuditLog::where('action', $action)->orderByDesc('id')->firstOrFail()->changed_fields;
    }

    private function createOtherAdminUser(): User
    {
        return User::factory()->admin()->create();
    }
}
