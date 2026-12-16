<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Holiday;
use App\Models\PayPeriod;
use App\Models\PayrollCarriedDay;
use App\Models\PayrollRun;
use App\Models\PaySchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollCarryOverTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    // run 1 (1-15 Sep) is computed on 13 Sep, so 13, 14 and 15 Sep are assumed, then approved
    private function approveFirstRunOnThe13th(Employee $employee, array $worked = []): PayrollRun
    {
        $this->travelToManila('2030-09-13 12:00:00');
        $period = $this->createPeriod();
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-12'));
        $this->logFullDays($employee, $worked);

        return $this->approveRun($this->computePeriod($period));
    }

    private function createOctoberPeriod(): PayPeriod
    {
        return PayPeriod::factory()->create([
            'pay_schedule_id' => PaySchedule::findDefault()->id, 'start_date' => '2030-10-01', 'end_date' => '2030-10-15', 'pay_date' => '2030-10-15', 'cutoff_index' => 1,
        ]);
    }

    public function test_e12_an_assumed_absence_and_rest_day_overtime_are_corrected_in_the_next_run(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $firstRun = $this->approveFirstRunOnThe13th($employee);
        $this->assertSame(3, PayrollCarriedDay::count());
        $this->assertSame(['2030-09-13', '2030-09-14', '2030-09-15'], PayrollCarriedDay::orderBy('date')->get()->map(fn ($day) => $day->date->toDateString())->all());
        $this->travelToManila('2030-10-02 12:00:00');
        $this->logFullDays($employee, ['2030-09-14'], '08:00:00', '12:00:00');
        $this->approveOvertime($employee, '2030-09-14', '4.00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-16', '2030-09-30'));

        $line = $this->findLine($this->computePeriod($this->createSecondPeriod()), $employee);
        $carriedItems = $line->items->where('source', 'carry_over');

        $this->assertSame('1379.31', $carriedItems->firstWhere('code', 'ABSENCES')->amount);
        $this->assertSame('896.55', $carriedItems->firstWhere('code', 'OVERTIME')->amount);
        $this->assertStringEndsWith('2030-09-13 to 2030-09-15', $carriedItems->firstWhere('code', 'ABSENCES')->remarks);
        $this->assertStringStartsWith('Rest day 130%', $carriedItems->firstWhere('code', 'OVERTIME')->remarks);
        $this->assertSame(3, $line->carried_days);
        $this->assertSame('14517.24', $line->gross_pay);
        $this->assertSame('2340.52', $line->employee_shares);
        $this->assertSame('12176.72', $line->taxable_pay);
        $this->assertSame('263.96', $line->withholding_tax);
        $this->assertSame('11912.76', $line->net_pay);
        $this->assertSame('approved', $firstRun->status);
    }

    public function test_a_daily_employee_absent_on_an_assumed_day_loses_the_day_pay(): void
    {
        $employee = $this->createPaidEmployee('daily', '800.00');
        $this->approveFirstRunOnThe13th($employee);
        $this->travelToManila('2030-10-02 12:00:00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-16', '2030-09-30'));

        $line = $this->findLine($this->computePeriod($this->createSecondPeriod()), $employee);

        $this->assertSame('800.00', $line->items->firstWhere('source', 'carry_over')->amount);
        $this->assertSame('ABSENCES', $line->items->firstWhere('source', 'carry_over')->code);
        $this->assertSame('8800.00', $this->listItemAmounts($line)['BASIC']);
    }

    public function test_a_day_worked_as_scheduled_adds_no_carry_over_item(): void
    {
        $employee = $this->createPaidEmployee('daily', '800.00');
        $this->approveFirstRunOnThe13th($employee);
        $this->travelToManila('2030-10-02 12:00:00');
        $this->logFullDays($employee, ['2030-09-13']);
        $this->logFullDays($employee, $this->listWeekdays('2030-09-16', '2030-09-30'));

        $line = $this->findLine($this->computePeriod($this->createSecondPeriod()), $employee);

        $this->assertSame(0, $line->items->where('source', 'carry_over')->count());
        $this->assertSame(3, $line->carried_days);
    }

    public function test_a_day_that_is_not_final_waits_for_the_run_after(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->approveFirstRunOnThe13th($employee);
        $this->travelToManila('2030-09-15 12:00:00');
        $secondRun = $this->approveRun($this->computePeriod($this->createSecondPeriod()));

        $secondLine = $this->findLine($secondRun, $employee);
        $openDates = PayrollCarriedDay::whereNull('settled_line_id')->whereDate('date', '<=', '2030-09-15')->orderBy('date')->get()->map(fn ($day) => $day->date->toDateString())->all();

        $this->assertNull($secondRun->findAsOf());
        $this->assertSame(2, $secondLine->carried_days);
        $this->assertSame(['2030-09-15'], $openDates);
    }

    public function test_a_carried_day_is_settled_once(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->approveFirstRunOnThe13th($employee);
        $this->travelToManila('2030-10-02 12:00:00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-16', '2030-09-30'));
        $secondRun = $this->approveRun($this->computePeriod($this->createSecondPeriod()));
        $this->travelToManila('2030-10-20 12:00:00');
        $this->logFullDays($employee, $this->listWeekdays('2030-10-01', '2030-10-15'));

        $thirdLine = $this->findLine($this->computePeriod($this->createOctoberPeriod()), $employee);

        $settledLineId = $this->findLine($secondRun, $employee)->id;
        $this->assertSame(3, PayrollCarriedDay::where('settled_line_id', $settledLineId)->count());
        $this->assertSame(0, $thirdLine->carried_days);
        $this->assertSame(0, $thirdLine->items->where('source', 'carry_over')->count());
    }

    public function test_c8_an_employee_excluded_from_the_next_run_gets_the_difference_in_the_run_after(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $colleague = $this->createPaidEmployee('monthly', '20000.00');
        $this->approveFirstRunOnThe13th($employee);
        $this->travelToManila('2030-10-02 12:00:00');
        $this->logFullDays($colleague, $this->listWeekdays('2030-09-16', '2030-09-30'));
        $secondRun = $this->createRegularRun($this->createSecondPeriod());
        $secondRun->members()->create(['employee_id' => $employee->id, 'is_excluded' => true, 'exclusion_reason' => 'On hold', 'excluded_by' => $this->findPreparer()->id]);
        $this->approveRun($this->computeRun($secondRun));
        $this->assertSame(3, PayrollCarriedDay::whereNull('settled_line_id')->where('employee_id', $employee->id)->whereDate('date', '<=', '2030-09-15')->count());
        $this->travelToManila('2030-10-20 12:00:00');
        $this->logFullDays($employee, $this->listWeekdays('2030-10-01', '2030-10-15'));

        $thirdRun = $this->approveRun($this->computePeriod($this->createOctoberPeriod()));

        $thirdLine = $this->findLine($thirdRun, $employee);
        $this->assertSame('1379.31', $thirdLine->items->firstWhere('source', 'carry_over')->amount);
        $this->assertSame(3, PayrollCarriedDay::where('settled_line_id', $thirdLine->id)->count());
    }

    public function test_c8_a_holiday_added_after_days_were_assumed_is_applied_once_later(): void
    {
        $employee = $this->createPaidEmployee('daily', '800.00');
        $this->approveFirstRunOnThe13th($employee, ['2030-09-13']);
        $this->addHoliday('2030-09-13', Holiday::TYPE_SPECIAL_NON_WORKING);
        $this->travelToManila('2030-10-02 12:00:00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-16', '2030-09-30'));

        $secondRun = $this->approveRun($this->computePeriod($this->createSecondPeriod()));

        $line = $this->findLine($secondRun, $employee);
        $this->assertSame('800.00', $line->items->firstWhere('source', 'carry_over')->amount);
        $this->assertSame(0, PayrollCarriedDay::whereNull('settled_line_id')->whereDate('date', '<=', '2030-09-15')->count());
    }

    public function test_c7_a_date_already_paid_by_an_overlapping_period_is_not_paid_again(): void
    {
        $this->travelToManila('2030-10-02 12:00:00');
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $employee->payScheduleAssignments()->create(['pay_schedule_id' => PaySchedule::factory()->weekly()->create()->id, 'effective_from' => '2030-09-20']);
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-30'));
        $this->approveRun($this->computePeriod($this->createPeriod()));
        $this->approveRun($this->computePeriod($this->createSecondPeriod()));
        $weeklySchedule = $employee->findPayScheduleAssignmentOn(CarbonImmutable::parse('2030-09-25'))->paySchedule;
        $weeklyPeriod = PayPeriod::factory()->create(['pay_schedule_id' => $weeklySchedule->id, 'start_date' => '2030-09-21', 'end_date' => '2030-09-27', 'pay_date' => '2030-09-27', 'cutoff_index' => 3]);

        $weeklyLine = $this->findLine($this->computePeriod($weeklyPeriod), $employee);

        $this->assertSame('0.00', $weeklyLine->gross_pay);
        $this->assertSame(0, $weeklyLine->items->where('code', 'BASIC')->count());
    }

    public function test_the_cutoff_is_empty_and_every_day_assumed_when_computed_before_the_period_starts(): void
    {
        $this->travelToManila('2030-09-15 12:00:00');
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $run = $this->computePeriod($this->createSecondPeriod());

        $line = $this->findLine($run, $employee);

        $this->assertNull($run->findAsOf());
        $this->assertSame('2030-09-14', $run->data_through->toDateString());
        $this->assertSame(11, $line->assumed_days);
        $this->assertSame('15000.00', $line->gross_pay);
        $this->assertContains('days_assumed', $line->warnings);
    }
}
