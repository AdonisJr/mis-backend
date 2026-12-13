<?php

namespace Tests\Feature;

use App\Models\Holiday;
use App\Models\OvertimeRequest;
use App\Models\PaySchedule;
use App\Support\TimekeepingSummaryBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithTimekeeping;
use Tests\TestCase;

class TimekeepingSummaryTest extends TestCase
{
    use InteractsWithTimekeeping;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function buildSummaryUrl(int $periodId): string
    {
        return self::HR_URL.'/pay-periods/'.$periodId.'/timekeeping-summary';
    }

    public function test_the_summary_returns_the_keys_in_name_order_for_the_members_only(): void
    {
        $period = $this->createPeriod();
        $this->createScheduledEmployee(['last_name' => 'Zamora']);
        $this->createScheduledEmployee(['last_name' => 'Abad']);
        $outsider = $this->createScheduledEmployee(['last_name' => 'Cruz']);
        $outsider->payScheduleAssignments()->create(['pay_schedule_id' => PaySchedule::factory()->weekly()->create()->id, 'effective_from' => '2025-01-01']);

        $summaryResponse = $this->withToken($this->hrToken)->getJson($this->buildSummaryUrl($period->id))->assertOk();

        $this->assertSame(self::SUMMARY_KEYS, array_keys($summaryResponse->json()));
        $this->assertSame(self::PERIOD_SUMMARY_KEYS, array_keys($summaryResponse->json('pay_period')));
        $this->assertSame(['Abad', 'Zamora'], array_column(array_column($summaryResponse->json('rows'), 'employee'), 'last_name'));
        $this->assertSame(self::SUMMARY_ROW_KEYS, array_keys($summaryResponse->json('rows.0')));
        $this->assertSame(self::EMPLOYEE_REF_KEYS, array_keys($summaryResponse->json('rows.0.employee')));
        $this->assertSame(['regular', 'rest_day', 'holiday'], array_keys($summaryResponse->json('rows.0.overtime_minutes')));
        $this->assertFalse($summaryResponse->json('is_locked'));
    }

    public function test_a_fortnight_adds_up_every_figure(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createScheduledEmployee();
        Holiday::factory()->create(['date' => '2030-09-04', 'type' => Holiday::TYPE_REGULAR]);
        foreach ([['2030-09-02', '07:46:00', '16:00:00'], ['2030-09-03', '07:30:00', '16:30:00'], ['2030-09-05', '07:30:00', null], ['2030-09-09', '07:30:00', '16:30:00'], ['2030-09-10', '07:30:00', '16:30:00']] as [$date, $timeIn, $timeOut]) {
            $this->logTap($employee, $date.' '.$timeIn);
            $timeOut === null || $this->logTap($employee, $date.' '.$timeOut);
        }

        $row = $this->withToken($this->hrToken)->getJson($this->buildSummaryUrl($period->id))->assertOk()->json('rows.0');

        $this->assertSame([5, 4, 5, 1, 0, 16, 30, 1, true === false], [
            $row['days_worked'], $row['absences'], $row['rest_days'], $row['holidays'], $row['on_leave_days'],
            $row['late_minutes'], $row['undertime_minutes'], $row['missing_out_days'], $row['is_locked'],
        ]);
    }

    public function test_overtime_is_split_by_the_type_of_the_day(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createScheduledEmployee();
        Holiday::factory()->create(['date' => '2030-09-04', 'type' => Holiday::TYPE_REGULAR]);
        $this->logTap($employee, '2030-09-09 07:30:00');
        $this->logTap($employee, '2030-09-09 18:00:00');
        $this->logTap($employee, '2030-09-07 08:00:00');
        $this->logTap($employee, '2030-09-07 12:00:00');
        $this->logTap($employee, '2030-09-04 09:00:00');
        $this->logTap($employee, '2030-09-04 11:00:00');
        foreach ([['2030-09-09', '1.00'], ['2030-09-07', '5.00'], ['2030-09-04', '1.00']] as [$date, $hours]) {
            OvertimeRequest::factory()->approved()->create(['employee_id' => $employee->id, 'date' => $date, 'hours' => $hours]);
        }

        $overtimeMinutes = $this->withToken($this->hrToken)->getJson($this->buildSummaryUrl($period->id))->assertOk()->json('rows.0.overtime_minutes');

        $this->assertSame(['regular' => 60, 'rest_day' => 240, 'holiday' => 60], $overtimeMinutes);
    }

    public function test_the_summary_counts_only_finished_days_and_is_empty_before_the_start(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createScheduledEmployee();
        $this->travelToManila('2030-09-10 12:00:00');
        $this->logTap($employee, '2030-09-10 07:30:00');

        $midResponse = $this->withToken($this->hrToken)->getJson($this->buildSummaryUrl($period->id))->assertOk();

        $this->assertSame('2030-09-09', $midResponse->json('as_of'));
        $this->assertSame([3, 0, 0], [$midResponse->json('rows.0.rest_days'), $midResponse->json('rows.0.missing_out_days'), $midResponse->json('rows.0.on_leave_days')]);
        $this->assertSame(9, $midResponse->json('rows.0.days_worked') + $midResponse->json('rows.0.absences') + $midResponse->json('rows.0.rest_days') + $midResponse->json('rows.0.holidays'));

        $this->travelToManila('2030-08-31 12:00:00');
        $earlyResponse = $this->withToken($this->hrToken)->getJson($this->buildSummaryUrl($period->id))->assertOk();

        $this->assertNull($earlyResponse->json('as_of'));
        $this->assertSame([0, 0, 0, 0, 0, 0], [
            $earlyResponse->json('rows.0.days_worked'), $earlyResponse->json('rows.0.absences'), $earlyResponse->json('rows.0.rest_days'),
            $earlyResponse->json('rows.0.late_minutes'), $earlyResponse->json('rows.0.missing_out_days'), $earlyResponse->json('rows.0.overtime_minutes.regular'),
        ]);
    }

    public function test_the_in_process_builder_returns_the_same_figures_as_the_json(): void
    {
        $period = $this->createPeriod();
        $employee = $this->createScheduledEmployee();
        $this->logTap($employee, '2030-09-02 07:50:00');
        $this->logTap($employee, '2030-09-02 16:30:00');

        $jsonRows = $this->withToken($this->hrToken)->getJson($this->buildSummaryUrl($period->id))->assertOk()->json('rows');
        $builtRows = (new TimekeepingSummaryBuilder($period))->build();

        $this->assertCount(1, $builtRows);
        $this->assertSame($employee->id, $builtRows[0]['employee']->id);
        $this->assertSame($jsonRows[0], [...$builtRows[0], 'employee' => $jsonRows[0]['employee']]);
    }

    public function test_an_unknown_period_is_a_404(): void
    {
        $this->withToken($this->hrToken)->getJson($this->buildSummaryUrl(self::MISSING_ID))->assertNotFound();
    }
}
