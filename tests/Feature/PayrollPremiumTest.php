<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Holiday;
use App\Models\PayrollRunLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollPremiumTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    private const REST_DAY = '2030-09-07';

    private const OTHER_REST_DAY = '2030-09-14';

    private const WEEKDAY = '2030-09-04';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    // ten worked hours from 08:00, all approved
    private function workTenHours(Employee $employee, string $date): void
    {
        $this->logFullDays($employee, [$date], '08:00:00', '18:00:00');
        $this->approveOvertime($employee, $date, '10.00');
    }

    /** @return list<string> the amounts of the items with one code, first hours first */
    private function listCodeAmounts(PayrollRunLine $line, string $code): array
    {
        return $line->items->where('code', $code)->pluck('amount')->all();
    }

    public function test_work_on_a_rest_day_pays_130_percent_for_eight_hours_and_169_beyond(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('daily', '800.00');
        $this->workTenHours($employee, self::REST_DAY);

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame(['1040.00', '338.00'], $this->listCodeAmounts($line, 'OVERTIME'));
        $this->assertStringStartsWith('Rest day 130%', $line->items->where('code', 'OVERTIME')->first()->remarks);
    }

    public function test_work_on_a_special_holiday_pays_130_and_169_without_basic_pay(): void
    {
        $period = $this->createPeriod();
        $this->addHoliday(self::WEEKDAY, Holiday::TYPE_SPECIAL_NON_WORKING);
        $employee = $this->createPaidEmployee('daily', '800.00');
        $this->workTenHours($employee, self::WEEKDAY);

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame(['1040.00', '338.00'], $this->listCodeAmounts($line, 'HOLIDAY_PAY'));
        $this->assertSame('0.00', $this->listItemAmounts($line)['BASIC']);
    }

    public function test_work_on_a_special_holiday_that_is_a_rest_day_pays_150_and_195(): void
    {
        $period = $this->createPeriod();
        $this->addHoliday(self::OTHER_REST_DAY, Holiday::TYPE_SPECIAL_NON_WORKING);
        $employee = $this->createPaidEmployee('daily', '800.00');
        $this->workTenHours($employee, self::OTHER_REST_DAY);

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame(['1200.00', '390.00'], $this->listCodeAmounts($line, 'HOLIDAY_PAY'));
    }

    public function test_work_on_a_regular_holiday_pays_the_premium_on_top_of_the_paid_day(): void
    {
        $period = $this->createPeriod();
        $this->addHoliday(self::WEEKDAY);
        $employee = $this->createPaidEmployee('daily', '800.00');
        $this->workTenHours($employee, self::WEEKDAY);

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame(['800.00', '520.00'], $this->listCodeAmounts($line, 'HOLIDAY_PAY'));
        $this->assertSame('800.00', $this->listItemAmounts($line)['BASIC']);
        $this->assertStringStartsWith('Regular holiday 100%', $line->items->where('code', 'HOLIDAY_PAY')->first()->remarks);
    }

    public function test_work_on_a_regular_holiday_that_is_a_rest_day_pays_260_less_the_paid_day_and_338_beyond(): void
    {
        $period = $this->createPeriod();
        $this->addHoliday(self::OTHER_REST_DAY);
        $employee = $this->createPaidEmployee('daily', '800.00');
        $this->workTenHours($employee, self::OTHER_REST_DAY);

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame(['1280.00', '676.00'], $this->listCodeAmounts($line, 'HOLIDAY_PAY'));
        $this->assertSame('800.00', $this->listItemAmounts($line)['BASIC']);
    }

    public function test_a_monthly_employee_on_a_weekday_special_holiday_gets_only_the_extra_30_percent(): void
    {
        $period = $this->createPeriod();
        $this->addHoliday(self::WEEKDAY, Holiday::TYPE_SPECIAL_NON_WORKING);
        $employee = $this->createPaidEmployee('monthly', '17400.00');
        $this->workTenHours($employee, self::WEEKDAY);

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame(['240.00', '338.00'], $this->listCodeAmounts($line, 'HOLIDAY_PAY'));
        $this->assertSame('100.0000', $line->hourly_rate);
    }
}
