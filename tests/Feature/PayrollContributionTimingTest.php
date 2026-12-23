<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayPeriod;
use App\Models\PaySchedule;
use App\Support\PagIbigCalculator;
use App\Support\PhilHealthCalculator;
use App\Support\SssCalculator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollContributionTimingTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function logMonth(Employee $employee): void
    {
        $this->logFullDays($employee, $this->listWeekdays('2030-09-01', '2030-09-30'));
    }

    // the employee shares of the three agencies on a monthly base, as the calculators give them
    private function calculateMonthShares(string $base): string
    {
        $payDate = CarbonImmutable::parse('2030-09-30');
        $total = BigDecimal::of(SssCalculator::forPayDate($payDate)->calculate($base)['ee_total'])
            ->plus(PhilHealthCalculator::forPayDate($payDate)->calculate($base)['ee_share'])
            ->plus(PagIbigCalculator::forPayDate($payDate)->calculate($base)['ee_share']);

        return (string) $total->toScale(2);
    }

    public function test_the_second_timing_takes_nothing_in_the_first_period_and_the_whole_month_in_the_second(): void
    {
        $firstPeriod = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->travelToManila('2030-10-02 12:00:00');
        $this->logMonth($employee);
        $secondPeriod = $this->createSecondPeriod();

        $firstRun = $this->computePeriod($firstPeriod);
        $this->assertSame('0.00', $this->findLine($firstRun, $employee)->employee_shares);
        $this->approveRun($firstRun);
        $secondLine = $this->findLine($this->computePeriod($secondPeriod), $employee);

        $this->assertSame($this->calculateMonthShares('30000.00'), $secondLine->employee_shares);
    }

    public function test_the_first_timing_takes_the_whole_month_in_the_first_period_and_trues_up_to_nothing(): void
    {
        $firstPeriod = $this->createPeriod();
        $this->setTimings('first');
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->travelToManila('2030-10-02 12:00:00');
        $this->logMonth($employee);
        $secondPeriod = $this->createSecondPeriod();

        $firstRun = $this->computePeriod($firstPeriod);
        $this->assertSame($this->calculateMonthShares('30000.00'), $this->findLine($firstRun, $employee)->employee_shares);
        $this->approveRun($firstRun);
        $secondLine = $this->findLine($this->computePeriod($secondPeriod), $employee);

        $this->assertSame('0.00', $secondLine->employee_shares);
        $this->assertSame([], $secondLine->items->whereIn('kind', ['employee_share', 'employer_share'])->all());
    }

    public function test_e6_the_split_timing_takes_half_in_each_period(): void
    {
        $firstPeriod = $this->createPeriod();
        $this->setTimings('split');
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->travelToManila('2030-10-02 12:00:00');
        $this->logMonth($employee);
        $secondPeriod = $this->createSecondPeriod();

        $firstRun = $this->computePeriod($firstPeriod);
        $this->approveRun($firstRun);
        $secondRun = $this->computePeriod($secondPeriod);

        foreach ([$firstRun, $secondRun] as $run) {
            $line = $this->findLine($run, $employee);
            $this->assertSame('1225.00', $line->employee_shares);
            $this->assertSame('13775.00', $line->taxable_pay);
            $this->assertSame('503.70', $line->withholding_tax);
            $this->assertSame('13271.30', $line->net_pay);
            $this->assertSame('1990.00', $line->employer_shares);
        }
    }

    public function test_a_monthly_schedule_takes_the_whole_month_in_its_only_period(): void
    {
        $schedule = PaySchedule::factory()->monthly()->create();
        $period = PayPeriod::factory()->create([
            'pay_schedule_id' => $schedule->id, 'start_date' => '2030-09-01', 'end_date' => '2030-09-30', 'pay_date' => '2030-09-30', 'cutoff_index' => 1,
        ]);
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $employee->payScheduleAssignments()->create(['pay_schedule_id' => $schedule->id, 'effective_from' => '2025-01-01']);
        $this->travelToManila('2030-10-02 12:00:00');
        $this->logMonth($employee);

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame($this->calculateMonthShares('30000.00'), $line->employee_shares);
        $this->assertSame('monthly', $line->pay_frequency);
        $this->assertSame('30000.00', $line->gross_pay);
    }

    public function test_a_weekly_schedule_with_the_split_timing_takes_a_quarter_in_each_non_last_period(): void
    {
        $this->setTimings('split');
        $schedule = PaySchedule::factory()->weekly()->create();
        $period = PayPeriod::factory()->create([
            'pay_schedule_id' => $schedule->id, 'start_date' => '2030-08-31', 'end_date' => '2030-09-06', 'pay_date' => '2030-09-06', 'cutoff_index' => 1,
        ]);
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $employee->payScheduleAssignments()->create(['pay_schedule_id' => $schedule->id, 'effective_from' => '2025-01-01']);
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-06'));
        $payDate = CarbonImmutable::parse('2030-09-06');
        $expectedSssShare = BigDecimal::of(SssCalculator::forPayDate($payDate)->calculate('30000.00')['ee_share'])->dividedBy(4, 2, RoundingMode::HalfUp);

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame((string) $expectedSssShare, $this->listItemAmounts($line)['SSS_EE']);
        $this->assertSame('7500.00', $line->gross_pay);
        $this->assertSame('weekly', $line->pay_frequency);
    }

    public function test_a_separating_employee_takes_the_month_in_the_period_they_leave(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00', ['employment_status' => Employee::STATUS_SEPARATED, 'separation_date' => '2030-09-10', 'separation_reason' => 'Resigned']);
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-10'));

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame('987.50', $line->employee_shares);
        $this->assertSame('1522.50', $line->employer_shares);
    }

    public function test_an_employee_hired_after_the_chosen_cutoff_takes_the_month_in_their_first_period(): void
    {
        $this->setTimings('first');
        $secondPeriod = $this->createSecondPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00', ['hire_date' => '2030-09-24']);
        $this->travelToManila('2030-10-02 12:00:00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-24', '2030-09-30'));

        $line = $this->findLine($this->computePeriod($secondPeriod), $employee);

        $this->assertSame('6818.18', $line->gross_pay);
        $this->assertSame('736.36', $line->employee_shares);
        $this->assertSame('1096.36', $line->employer_shares);
    }
}
