<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeRecurringItem;
use App\Models\PayPeriod;
use App\Models\PaySchedule;
use App\Support\PayPeriodShare;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollProrationTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    public function test_e7_an_employee_hired_in_the_period_is_paid_for_the_days_from_the_hire(): void
    {
        $period = $this->createSecondPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00', ['hire_date' => '2030-09-24']);
        $this->travelToManila('2030-10-02 12:00:00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-24', '2030-09-30'));

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame('6818.18', $line->gross_pay);
        $this->assertSame('736.36', $line->employee_shares);
        $this->assertSame('0.00', $line->withholding_tax);
        $this->assertSame('6081.82', $line->net_pay);
        $this->assertSame('1096.36', $line->employer_shares);
    }

    public function test_e8_an_employee_who_leaves_in_the_period_is_paid_to_the_separation_date(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00', ['employment_status' => Employee::STATUS_SEPARATED, 'separation_date' => '2030-09-10', 'separation_reason' => 'Resigned']);
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-10'));

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame('10500.00', $line->gross_pay);
        $this->assertSame('987.50', $line->employee_shares);
        $this->assertSame('0.00', $line->withholding_tax);
        $this->assertSame('9512.50', $line->net_pay);
        $this->assertSame('1522.50', $line->employer_shares);
    }

    public function test_e9_a_rate_change_in_the_period_splits_the_basic_pay_in_two_stretches(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $this->changeRate($employee, '33000.00', '2030-09-09');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame(['7500.00', '8250.00'], $line->items->where('code', 'BASIC')->pluck('amount')->all());
        $this->assertSame('15750.00', $line->gross_pay);
        $this->assertSame('33000.00', $line->rate);
    }

    public function test_a_change_of_pay_basis_in_the_period_pays_each_stretch_on_its_own_basis(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $employee->rateChanges()->create([
            'pay_basis' => 'daily', 'rate' => '800.00', 'effective_date' => '2030-09-09', 'reason' => 'Basis change', 'recorded_by_user_id' => $this->findPreparer()->id,
        ]);
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-13'));

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame(['7500.00', '4000.00'], $line->items->where('code', 'BASIC')->pluck('amount')->all());
        $this->assertSame('daily', $line->pay_basis);
    }

    public function test_a_recurring_item_is_not_prorated_for_a_part_period(): void
    {
        $period = $this->createSecondPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00', ['hire_date' => '2030-09-24']);
        EmployeeRecurringItem::factory()->create(['employee_id' => $employee->id, 'pay_item_type_id' => $this->findType('TRANSPORTATION')->id, 'amount' => '1000.00', 'start_date' => '2020-01-01']);
        $this->travelToManila('2030-10-02 12:00:00');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-24', '2030-09-30'));

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame('1000.00', $this->listItemAmounts($line)['TRANSPORTATION']);
        $this->assertSame('7818.18', $line->gross_pay);
    }

    public function test_the_weekly_period_pays_of_a_month_add_up_to_the_monthly_rate(): void
    {
        $schedule = PaySchedule::factory()->weekly()->create();
        $weekEnds = ['2030-09-06', '2030-09-13', '2030-09-20', '2030-09-27'];
        $periods = [];

        foreach ($weekEnds as $position => $weekEnd) {
            $periods[] = PayPeriod::factory()->create([
                'pay_schedule_id' => $schedule->id,
                'start_date' => date('Y-m-d', strtotime($weekEnd.' -6 days')),
                'end_date' => $weekEnd,
                'pay_date' => $weekEnd,
                'cutoff_index' => $position + 1,
            ]);
        }

        $periodPays = array_map(fn (PayPeriod $period) => (new PayPeriodShare($period))->splitMonthlyAmount(BigDecimal::of('30000.02')), $periods);

        $this->assertSame('7500.01', (string) $periodPays[0]);
        $this->assertSame('7499.99', (string) $periodPays[3]);
        $this->assertSame('30000.02', (string) array_reduce($periodPays, fn (BigDecimal $total, BigDecimal $pay) => $total->plus($pay), BigDecimal::zero()));
    }
}
