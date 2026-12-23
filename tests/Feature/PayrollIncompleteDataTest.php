<?php

namespace Tests\Feature;

use App\Models\PayItemType;
use App\Models\PayrollRun;
use App\Models\StatutoryTableVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Concerns\InteractsWithPayrollRuns;
use Tests\TestCase;

class PayrollIncompleteDataTest extends TestCase
{
    use InteractsWithPayrollRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    public function test_an_employee_without_a_pay_basis_is_blocked(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00', ['pay_basis' => null]);

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame(['missing_pay_basis'], $line->blockers);
    }

    public function test_an_employee_without_a_rate_is_blocked(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createScheduledEmployee(['pay_basis' => 'monthly']);

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame(['missing_rate'], $line->blockers);
    }

    public function test_an_employee_without_a_work_schedule_is_blocked(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $employee->workScheduleAssignments()->delete();

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertContains('missing_work_schedule', $line->blockers);
    }

    public function test_an_off_cycle_employee_without_a_pay_schedule_is_blocked(): void
    {
        $employee = $this->createPaidEmployee('monthly', '30000.00');
        $employee->payScheduleAssignments()->delete();
        $run = PayrollRun::factory()->create(['prepared_by' => $this->findPreparer()->id]);
        $run->members()->create(['employee_id' => $employee->id, 'is_excluded' => false]);

        $line = $this->findLine($this->computeRun($run), $employee);

        $this->assertSame(['missing_pay_schedule'], $line->blockers);
    }

    public function test_a_rate_that_starts_after_the_period_start_is_used_and_flagged(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createScheduledEmployee(['pay_basis' => 'daily']);
        $this->changeRate($employee, '800.00', '2030-09-09');
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-12'));

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertContains('rate_starts_late', $line->warnings);
        $this->assertSame([], $line->blockers);
        $this->assertSame('800.0000', $line->items->where('code', 'BASIC')->first()->rate);
    }

    public function test_an_employee_without_a_hire_date_is_paid_for_the_whole_period(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00', ['hire_date' => null]);
        $this->logFullDays($employee, $this->listWeekdays('2030-09-02', '2030-09-12'));

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertSame([], $line->blockers);
        $this->assertSame('15000.00', $line->items->where('code', 'BASIC')->first()->amount);
    }

    public function test_an_employee_without_a_card_and_without_taps_is_paid_the_schedule_and_warned(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createPaidEmployee('monthly', '30000.00', ['rfid' => null]);

        $line = $this->findLine($this->computePeriod($period), $employee);

        $this->assertContains('no_time_records', $line->warnings);
        $this->assertSame('15000.00', $line->gross_pay);
        $this->assertSame(0, $line->items->where('code', 'ABSENCES')->count());
    }

    public function test_a_missing_statutory_table_stops_the_compute(): void
    {
        $period = $this->createPeriod();
        $this->createPaidEmployee('monthly', '30000.00');
        StatutoryTableVersion::where('agency', StatutoryTableVersion::AGENCY_SSS)->delete();
        $run = $this->createRegularRun($period);

        try {
            $this->computeRun($run);
            $this->fail('The compute should have been refused.');
        } catch (ValidationException $exception) {
            $this->assertSame(['statutory_tables'], array_keys($exception->errors()));
            $this->assertSame(0, $run->lines()->count());
        }
    }

    public function test_a_missing_pay_item_type_stops_the_compute(): void
    {
        $period = $this->createPeriod();
        $this->createPaidEmployee('monthly', '30000.00');
        PayItemType::where('code', 'OVERTIME')->delete();
        $run = $this->createRegularRun($period);

        try {
            $this->computeRun($run);
            $this->fail('The compute should have been refused.');
        } catch (ValidationException $exception) {
            $this->assertSame(['pay_item_types'], array_keys($exception->errors()));
            $this->assertSame(0, $run->lines()->count());
        }
    }
}
