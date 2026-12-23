<?php

namespace Tests\Feature\Concerns;

use App\Jobs\GeneratePayslipPdfs;
use App\Models\ContributionTiming;
use App\Models\Employee;
use App\Models\EmployeeRateChange;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PayItemType;
use App\Models\PayPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\PaySchedule;
use App\Models\User;
use App\Support\PayrollRunApproval;
use App\Support\PayrollRunBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

trait InteractsWithPayrollRuns
{
    use InteractsWithTimekeeping;

    private const PAYROLL_RUNS_URL = self::HR_URL.'/payroll-runs';

    private const PAYROLL_EXCLUSIONS_URL = self::HR_URL.'/payroll-run-exclusions';

    private const PAYROLL_ADJUSTMENTS_URL = self::HR_URL.'/payroll-run-adjustments';

    private const PAYROLL_LINES_URL = self::HR_URL.'/payroll-run-lines';

    private const SECOND_PERIOD_START = '2030-09-16';

    private const SECOND_PERIOD_END = '2030-09-30';

    private const SECOND_PERIOD_PAY_DATE = '2030-09-30';

    private const RUN_KEYS = [
        'id', 'run_number', 'type', 'purpose', 'thirteenth_month_percent', 'status', 'pay_period', 'pay_date', 'as_of', 'totals', 'blocked_line_count', 'prepared_by', 'computed_by', 'computed_at',
        'approved_by', 'approved_at', 'cancelled_by', 'cancelled_at', 'cancel_reason', 'posted_at', 'paid_at', 'journal_entry_id', 'is_preparer', 'can_recompute', 'can_edit', 'can_approve', 'can_cancel',
        'can_record_payment', 'can_download_bank_file', 'generated_payslip_count', 'can_generate_payslips', 'can_download_payslips', 'can_email_payslips', 'created_at', 'updated_at',
    ];

    private const PAYROLL_EMPLOYEE_KEYS = ['id', 'employee_no', 'last_name', 'first_name', 'department'];

    private const RUN_PERIOD_KEYS = [...self::PERIOD_SUMMARY_KEYS, 'cutoff_index', 'pay_schedule_name', 'pay_frequency'];

    private const RUN_TOTAL_KEYS = ['employee_count', 'gross_pay', 'employee_shares', 'withholding_tax', 'deductions', 'deferred', 'net_pay', 'employer_shares'];

    private const RUN_DETAIL_KEYS = [...self::RUN_KEYS, 'lines', 'missing_employees', 'exclusions', 'employees', 'adjustments', 'posting', 'payments'];

    private const RUN_LINE_KEYS = [
        'id', 'employee', 'pay_basis', 'gross_pay', 'taxable_pay', 'employee_shares', 'withholding_tax', 'deductions', 'deferred', 'net_pay', 'employer_shares',
        'previous_net_pay', 'net_change_percent', 'flags', 'blockers', 'payment_method', 'is_paid', 'paid_on',
    ];

    private const RUN_LINE_DETAIL_KEYS = [
        ...self::RUN_LINE_KEYS, 'payroll_run', 'pay_frequency', 'rate', 'factor', 'daily_rate', 'hourly_rate', 'is_minimum_wage_earner', 'timekeeping', 'contribution_timings', 'items',
    ];

    private const RUN_LINE_TIMEKEEPING_KEYS = [
        'scheduled_days', 'days_worked', 'days_absent', 'paid_leave_days', 'holidays', 'late_minutes', 'undertime_minutes', 'overtime_minutes', 'missing_out_days', 'assumed_days', 'carried_days',
    ];

    private const RUN_ITEM_KEYS = ['id', 'kind', 'source', 'code', 'name', 'taxable', 'quantity', 'unit', 'rate', 'amount', 'deferred_amount', 'remarks'];

    private const ADJUSTMENT_KEYS = ['id', 'payroll_run_id', 'employee', 'pay_item_type', 'amount', 'reason', 'created_by', 'updated_by', 'created_at', 'updated_at'];

    private const REGISTER_KEYS = ['payroll_run', 'columns', 'rows', 'department_totals', 'totals'];

    private const MONEY_KEYS = ['gross_pay', 'employee_shares', 'withholding_tax', 'deductions', 'deferred', 'net_pay', 'employer_shares'];

    // Laravel's setUpTraits calls this: approving through the API on the sync queue never renders PDFs here
    protected function setUpInteractsWithPayrollRuns(): void
    {
        Queue::fake([GeneratePayslipPdfs::class]);
    }

    private ?User $preparerUser = null;

    private ?User $approverUser = null;

    private function findPreparer(): User
    {
        return $this->preparerUser ??= User::where('email', 'hr@school.test')->firstOrFail();
    }

    private function findApprover(): User
    {
        return $this->approverUser ??= User::factory()->admin()->create();
    }

    // an employee on the seeded schedules with a card, so an absent day counts as an absence
    private function createPaidEmployee(string $basis, string $rate, array $employeeFields = []): Employee
    {
        $employee = $this->createScheduledEmployee([
            'pay_basis' => $basis,
            'rfid' => fake()->unique()->regexify('([0-9A-F]{2}:){4}[0-9A-F]{2}'),
            ...$employeeFields,
        ]);
        $employee->rateChanges()->create([
            'pay_basis' => $basis,
            'rate' => $rate,
            'effective_date' => '2020-01-01',
            'reason' => 'Test rate',
            'recorded_by_user_id' => $this->findPreparer()->id,
        ]);

        return $employee;
    }

    private function changeRate(Employee $employee, string $rate, string $effectiveDate): EmployeeRateChange
    {
        return $employee->rateChanges()->create([
            'pay_basis' => $employee->pay_basis,
            'rate' => $rate,
            'effective_date' => $effectiveDate,
            'reason' => 'Test change',
            'recorded_by_user_id' => $this->findPreparer()->id,
        ]);
    }

    private function createSecondPeriod(string $status = PayPeriod::STATUS_OPEN): PayPeriod
    {
        $period = PayPeriod::factory()->create([
            'pay_schedule_id' => PaySchedule::findDefault()->id,
            'start_date' => self::SECOND_PERIOD_START,
            'end_date' => self::SECOND_PERIOD_END,
            'pay_date' => self::SECOND_PERIOD_PAY_DATE,
            'cutoff_index' => 2,
        ]);
        $period->forceFill(['status' => $status])->save();

        return $period;
    }

    /** @param list<string> $dates */
    private function logFullDays(Employee $employee, array $dates, string $timeIn = '07:30:00', string $timeOut = '16:30:00'): void
    {
        foreach ($dates as $date) {
            $this->logTap($employee, $date.' '.$timeIn);
            $this->logTap($employee, $date.' '.$timeOut);
        }
    }

    // the weekdays of a range, Y-m-d, both ends included
    /** @return list<string> */
    private function listWeekdays(string $from, string $to): array
    {
        $weekdays = [];

        for ($date = CarbonImmutable::parse($from); $date->lessThanOrEqualTo($to); $date = $date->addDay()) {
            $date->isWeekday() && $weekdays[] = $date->toDateString();
        }

        return $weekdays;
    }

    private function createRegularRun(PayPeriod $period): PayrollRun
    {
        $run = PayrollRun::factory()->regular($period)->create(['prepared_by' => $this->findPreparer()->id]);
        $run->addPreparer($this->findPreparer());

        return $run;
    }

    // in process: the builder runs as the preparer would trigger it
    private function computeRun(PayrollRun $run): PayrollRun
    {
        DB::transaction(fn () => (new PayrollRunBuilder($run))->computeAll($this->findPreparer()));

        return $run->refresh();
    }

    private function approveRun(PayrollRun $run): PayrollRun
    {
        return DB::transaction(fn () => (new PayrollRunApproval($run, $this->findApprover()))->approve(), PayrollRun::TRANSACTION_ATTEMPTS);
    }

    private function findLine(PayrollRun $run, Employee $employee): PayrollRunLine
    {
        return $run->lines()->where('employee_id', $employee->id)->with('items')->firstOrFail();
    }

    // the items of a line as "code" => amount, for the codes that appear once
    /** @return array<string, string> */
    private function listItemAmounts(PayrollRunLine $line): array
    {
        return $line->items->mapWithKeys(fn ($item) => [$item->code => $item->amount])->all();
    }

    private function findType(string $code): PayItemType
    {
        return PayItemType::findByCode($code);
    }

    // an approved overtime request of the given hours, as the daily record reads it
    private function approveOvertime(Employee $employee, string $date, string $hours): void
    {
        OvertimeRequest::factory()->approved()->create(['employee_id' => $employee->id, 'date' => $date, 'hours' => $hours]);
    }

    private function addHoliday(string $date, string $type = Holiday::TYPE_REGULAR): void
    {
        Holiday::factory()->create(['date' => $date, 'type' => $type]);
    }

    private function approveLeave(Employee $employee, string $date, ?string $halfDayPortion = null): void
    {
        LeaveRequest::factory()->approved()->create([
            'employee_id' => $employee->id,
            'start_date' => $date,
            'end_date' => $date,
            'half_day_portion' => $halfDayPortion,
            'days' => $halfDayPortion === null ? '1.00' : '0.50',
            'days_by_year' => [2030 => $halfDayPortion === null ? '1.00' : '0.50'],
        ]);
    }

    // a regular run of the period, computed in process
    private function computePeriod(PayPeriod $period): PayrollRun
    {
        return $this->computeRun($this->createRegularRun($period));
    }

    // the same timing for the three contributions
    private function setTimings(string $timing): void
    {
        ContributionTiming::query()->update(['timing' => $timing]);
    }
}
