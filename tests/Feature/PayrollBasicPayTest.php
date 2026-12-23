<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeDailyRecord;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Support\TimekeepingSummaryBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollBasicPayTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function logFirstFortnight(Employee $employee): void
    {
        $this->logFullDays($employee, $this->listWeekdays('2030-09-01', '2030-09-15'));
    }

    public function test_e1_a_monthly_employee_with_a_full_fortnight_gets_half_the_monthly_rate(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFirstFortnight($employee);

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame('15000.00', $line->gross_pay);
        $this->assertSame('15000.00', $line->taxable_pay);
        $this->assertSame('687.45', $line->withholding_tax);
        $this->assertSame('0.00', $line->employee_shares);
        $this->assertSame('14312.55', $line->net_pay);
        $this->assertSame('monthly', $line->pay_basis);
        $this->assertSame('1379.3103', $line->daily_rate);
        $this->assertSame('172.4138', $line->hourly_rate);
    }

    public function test_e2_the_second_fortnight_takes_the_absence_tardiness_overtime_and_the_month_contributions(): void
    {
        $firstPeriod = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFirstFortnight($employee);
        $this->approveRun($this->computePeriod($firstPeriod));
        $this->travelToManila('2030-10-02 12:00:00');
        $secondPeriod = $this->createSecondPeriod();
        $workDays = array_diff($this->listWeekdays('2030-09-16', '2030-09-30'), ['2030-09-17', '2030-09-18', '2030-09-19']);
        $this->logFullDays($employee, $workDays);
        $this->logFullDays($employee, ['2030-09-18'], '08:20:00');
        $this->logFullDays($employee, ['2030-09-19'], '07:30:00', '18:30:00');
        $this->approveOvertime($employee, '2030-09-19', '2.00');

        $line = $this->findLine($this->computePeriod($secondPeriod), $employee);
        $amounts = $this->listItemAmounts($line);

        $this->assertSame('1379.31', $amounts['ABSENCES']);
        $this->assertSame('143.68', $amounts['TARDINESS']);
        $this->assertSame('431.03', $amounts['OVERTIME']);
        $this->assertSame('13908.04', $line->gross_pay);
        $this->assertSame('1000.00', $amounts['SSS_EE']);
        $this->assertSame('425.00', $amounts['SSS_MPF_EE']);
        $this->assertSame('711.93', $amounts['PHILHEALTH_EE']);
        $this->assertSame('200.00', $amounts['PAGIBIG_EE']);
        $this->assertSame('2336.93', $line->employee_shares);
        $this->assertSame('11571.11', $line->taxable_pay);
        $this->assertSame('173.12', $line->withholding_tax);
        $this->assertSame('11397.99', $line->net_pay);
        $this->assertSame('3791.92', $line->employer_shares);
    }

    public function test_e3_a_daily_employee_is_paid_for_paid_days_less_tardiness_plus_rest_day_work(): void
    {
        $period = $this->createPeriod();
        $this->addHoliday('2030-09-04');
        $employee = $this->createPaidEmployee('daily', '800.00');
        $presentDays = ['2030-09-02', '2030-09-03', '2030-09-05', '2030-09-06', '2030-09-09', '2030-09-10', '2030-09-11', '2030-09-12'];
        $this->logFullDays($employee, array_diff($presentDays, ['2030-09-05']));
        $this->logFullDays($employee, ['2030-09-05'], '08:30:00');
        $this->logFullDays($employee, ['2030-09-14'], '08:00:00', '12:00:00');
        $this->approveOvertime($employee, '2030-09-14', '4.00');

        $line = $this->findLine($this->computePeriod($period), $employee);
        $amounts = $this->listItemAmounts($line);

        $this->assertSame('7200.00', $amounts['BASIC']);
        $this->assertSame('100.00', $amounts['TARDINESS']);
        $this->assertSame('520.00', $amounts['OVERTIME']);
        $this->assertSame('7620.00', $line->gross_pay);
        $this->assertSame('0.00', $line->withholding_tax);
        $this->assertSame('7620.00', $line->net_pay);
        $this->assertArrayNotHasKey('ABSENCES', $amounts);
    }

    public function test_e4_an_hourly_employee_with_the_first_timing_takes_the_month_contributions_in_the_first_period(): void
    {
        $period = $this->createPeriod();
        $this->setTimings('first');
        $employee = $this->createPaidEmployee('hourly', '120.00');
        $this->logFullDays($employee, array_diff($this->listWeekdays('2030-09-02', '2030-09-13'), ['2030-09-13']));
        $this->logFullDays($employee, ['2030-09-13'], '07:30:00', '15:00:00');
        $this->approveLeave($employee, '2030-09-12');

        $line = $this->findLine($this->computePeriod($period), $employee);
        $amounts = $this->listItemAmounts($line);

        $this->assertSame('9600.00', $amounts['BASIC']);
        $this->assertSame('180.00', $amounts['TARDINESS']);
        $this->assertSame('9420.00', $line->gross_pay);
        $this->assertSame('1000.00', $amounts['SSS_EE']);
        $this->assertSame('50.00', $amounts['SSS_MPF_EE']);
        $this->assertSame('522.00', $amounts['PHILHEALTH_EE']);
        $this->assertSame('200.00', $amounts['PAGIBIG_EE']);
        $this->assertSame('1772.00', $line->employee_shares);
        $this->assertSame('7648.00', $line->taxable_pay);
        $this->assertSame('0.00', $line->withholding_tax);
        $this->assertSame('7648.00', $line->net_pay);
        $this->assertSame('2852.00', $line->employer_shares);
    }

    public function test_e5_the_second_period_trues_up_the_month_with_a_refund_of_the_over_taken_shares(): void
    {
        $firstPeriod = $this->createPeriod();
        $this->setTimings('first');
        $employee = $this->createPaidEmployee('hourly', '120.00');
        $this->logFullDays($employee, array_diff($this->listWeekdays('2030-09-02', '2030-09-13'), ['2030-09-13']));
        $this->logFullDays($employee, ['2030-09-13'], '07:30:00', '15:00:00');
        $this->approveLeave($employee, '2030-09-12');
        $this->approveRun($this->computePeriod($firstPeriod));
        $this->travelToManila('2030-10-02 12:00:00');
        $secondPeriod = $this->createSecondPeriod();
        $this->logFullDays($employee, $this->listWeekdays('2030-09-16', '2030-09-30'));

        $line = $this->findLine($this->computePeriod($secondPeriod), $employee);
        $amounts = $this->listItemAmounts($line);

        $this->assertSame('10560.00', $line->gross_pay);
        $this->assertSame('-50.00', $amounts['SSS_MPF_EE']);
        $this->assertSame('-22.50', $amounts['PHILHEALTH_EE']);
        $this->assertSame('-72.50', $line->employee_shares);
        $this->assertSame('10632.50', $line->taxable_pay);
        $this->assertSame('32.33', $line->withholding_tax);
        $this->assertSame('10600.17', $line->net_pay);
        $this->assertSame('-122.50', $line->employer_shares);
    }

    public function test_the_line_counts_equal_the_timekeeping_summary_row(): void
    {
        $period = $this->createPeriod();
        $this->addHoliday('2030-09-04');
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($employee, ['2030-09-02', '2030-09-03', '2030-09-06']);
        $this->logFullDays($employee, ['2030-09-05'], '07:50:00', '16:00:00');
        $this->logFullDays($employee, ['2030-09-09'], '07:30:00', '17:30:00');
        $this->approveOvertime($employee, '2030-09-09', '1.00');
        $this->logTap($employee, '2030-09-10 07:30:00');

        $line = $this->findLine($this->computePeriod($period), $employee);
        $summaryRow = (new TimekeepingSummaryBuilder($period))->build()[0];

        $this->assertSame($summaryRow['days_worked'], $line->days_worked);
        $this->assertSame($summaryRow['holidays'], $line->holidays);
        $this->assertSame($summaryRow['absences'], (int) $line->days_absent);
        $this->assertSame($summaryRow['late_minutes'], $line->late_minutes);
        $this->assertSame($summaryRow['undertime_minutes'], $line->undertime_minutes);
        $this->assertSame(array_sum($summaryRow['overtime_minutes']), $line->overtime_minutes);
        $this->assertSame($summaryRow['missing_out_days'], $line->missing_out_days);
    }

    public function test_a_missing_out_tap_is_flagged_and_the_day_is_paid(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($employee, array_diff($this->listWeekdays('2030-09-02', '2030-09-13'), ['2030-09-06']));
        $this->logTap($employee, '2030-09-06 07:30:00');

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame(1, $line->missing_out_days);
        $this->assertContains('missing_time_out', $line->warnings);
        $this->assertSame('15000.00', $line->gross_pay);
    }

    public function test_a_half_day_leave_on_an_absent_date_is_half_an_absence(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logFullDays($employee, array_diff($this->listWeekdays('2030-09-02', '2030-09-13'), ['2030-09-06']));
        $this->approveLeave($employee, '2030-09-06', LeaveRequest::PORTION_AM);

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame('0.5', $line->days_absent);
        $this->assertSame('0.5', $line->paid_leave_days);
        $this->assertSame('689.66', $this->listItemAmounts($line)['ABSENCES']);
    }

    public function test_a_present_date_with_a_half_day_leave_counts_as_one_day(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('daily', '800.00');
        $this->logFullDays($employee, array_diff($this->listWeekdays('2030-09-02', '2030-09-13'), ['2030-09-06']));
        $this->logFullDays($employee, ['2030-09-06'], '12:30:00', '16:30:00');
        $this->approveLeave($employee, '2030-09-06', LeaveRequest::PORTION_AM);

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame('8000.00', $this->listItemAmounts($line)['BASIC']);
        $this->assertSame('0.0', $line->days_absent);
    }

    public function test_an_employee_who_is_absent_all_period_never_goes_below_zero_and_keeps_the_factor_remainder(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->logTap($this->createPaidEmployee('monthly', '10000.00'), '2030-09-02 07:30:00');

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame('15000.00', $this->listItemAmounts($line)['BASIC']);
        $this->assertSame('13793.10', $this->listItemAmounts($line)['ABSENCES']);
        $this->assertSame('1206.90', $line->gross_pay);
        $this->assertSame('10.0', $line->days_absent);
    }

    public function test_a_special_holiday_is_unpaid_for_a_daily_employee_and_paid_to_a_monthly_one(): void
    {
        $period = $this->createPeriod();
        $this->addHoliday('2030-09-04', Holiday::TYPE_SPECIAL_NON_WORKING);
        $dailyEmployee = $this->createPaidEmployee('daily', '800.00');
        $monthlyEmployee = $this->createPaidEmployee('monthly', '30000.00');
        $weekdays = array_diff($this->listWeekdays('2030-09-02', '2030-09-13'), ['2030-09-04']);
        $this->logFullDays($dailyEmployee, $weekdays);
        $this->logFullDays($monthlyEmployee, $weekdays);

        $run = $this->computePeriod($period);

        $this->assertSame('7200.00', $this->listItemAmounts($this->findLine($run, $dailyEmployee))['BASIC']);
        $this->assertSame('15000.00', $this->listItemAmounts($this->findLine($run, $monthlyEmployee))['BASIC']);
    }

    public function test_a_paid_leave_day_is_paid_to_a_daily_employee(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('daily', '800.00');
        $this->logFullDays($employee, array_diff($this->listWeekdays('2030-09-02', '2030-09-13'), ['2030-09-10']));
        $this->approveLeave($employee, '2030-09-10');

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame('8000.00', $this->listItemAmounts($line)['BASIC']);
        $this->assertSame('1.0', $line->paid_leave_days);
        $this->assertSame(EmployeeDailyRecord::STATUS_ON_LEAVE, $employee->dailyRecords()->whereDate('date', '2030-09-10')->first()->status);
    }
}
