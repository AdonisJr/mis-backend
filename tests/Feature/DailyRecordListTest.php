<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\PayPeriod;
use App\Models\PaySchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithTimekeeping;
use Tests\TestCase;

class DailyRecordListTest extends TestCase
{
    use InteractsWithTimekeeping;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    public function test_period_mode_returns_the_exact_keys_for_the_members_only_in_name_order(): void
    {
        $period = $this->createPeriod();
        $secondMember = $this->createScheduledEmployee(['last_name' => 'Zamora', 'first_name' => 'Ana']);
        $firstMember = $this->createScheduledEmployee(['last_name' => 'Abad', 'first_name' => 'Ben']);
        $outsider = $this->createScheduledEmployee(['last_name' => 'Cruz']);
        $outsider->payScheduleAssignments()->create(['pay_schedule_id' => PaySchedule::factory()->weekly()->create()->id, 'effective_from' => '2025-01-01']);

        $listResponse = $this->withToken($this->hrToken)->getJson(self::DAILY_RECORDS_URL.'?pay_period_id='.$period->id)->assertOk();

        $this->assertSame(['pay_period', 'dates', 'employees', 'meta'], array_keys($listResponse->json()));
        $this->assertSame(self::PERIOD_SUMMARY_KEYS, array_keys($listResponse->json('pay_period')));
        $this->assertCount(15, $listResponse->json('dates'));
        $this->assertSame([self::PERIOD_START, self::PERIOD_END], [$listResponse->json('dates.0'), $listResponse->json('dates.14')]);
        $this->assertSame([$firstMember->id, $secondMember->id], array_column(array_column($listResponse->json('employees'), 'employee'), 'id'));
        $this->assertSame(['employee', 'records'], array_keys($listResponse->json('employees.0')));
        $this->assertSame(self::EMPLOYEE_REF_KEYS, array_keys($listResponse->json('employees.0.employee')));
        $this->assertCount(15, $listResponse->json('employees.0.records'));
        $this->assertSame(self::DAILY_RECORD_KEYS, array_keys($listResponse->json('employees.0.records.0')));
        $this->assertSame(self::PAGE_META_KEYS, array_keys($listResponse->json('meta')));
        $this->assertSame(2, $listResponse->json('meta.total'));
    }

    public function test_range_mode_filters_by_department_employee_and_search(): void
    {
        $department = Department::factory()->create();
        $firstEmployee = $this->createScheduledEmployee(['last_name' => 'Abad', 'first_name' => 'Ben', 'department_id' => $department->id]);
        $this->createScheduledEmployee(['last_name' => 'Cruz', 'first_name' => 'Dina']);
        $rangeUrl = self::DAILY_RECORDS_URL.'?date_from=2030-09-02&date_to=2030-09-04';

        $allResponse = $this->withToken($this->hrToken)->getJson($rangeUrl)->assertOk();

        $this->assertNull($allResponse->json('pay_period'));
        $this->assertSame(['2030-09-02', '2030-09-03', '2030-09-04'], $allResponse->json('dates'));
        $this->assertSame(2, $allResponse->json('meta.total'));
        $this->assertCount(3, $allResponse->json('employees.0.records'));
        $this->withToken($this->hrToken)->getJson($rangeUrl.'&department_id='.$department->id)->assertOk()->assertJsonCount(1, 'employees')->assertJsonPath('employees.0.employee.id', $firstEmployee->id);
        $this->withToken($this->hrToken)->getJson($rangeUrl.'&employee_id='.$firstEmployee->id)->assertOk()->assertJsonCount(1, 'employees');
        $this->withToken($this->hrToken)->getJson($rangeUrl.'&search=dina')->assertOk()->assertJsonCount(1, 'employees')->assertJsonPath('employees.0.employee.last_name', 'Cruz');
    }

    public function test_the_list_shows_fifteen_employees_per_page(): void
    {
        for ($employeeNumber = 1; $employeeNumber <= 16; $employeeNumber++) {
            $this->createScheduledEmployee(['last_name' => sprintf('Perez%02d', $employeeNumber)]);
        }

        $rangeUrl = self::DAILY_RECORDS_URL.'?date_from=2030-09-02&date_to=2030-09-02';

        $this->withToken($this->hrToken)->getJson($rangeUrl)->assertOk()->assertJsonCount(15, 'employees')->assertJsonPath('meta.total', 16)->assertJsonPath('meta.last_page', 2);
        $this->withToken($this->hrToken)->getJson($rangeUrl.'&page=2')->assertOk()->assertJsonCount(1, 'employees')->assertJsonPath('meta.current_page', 2);
    }

    public function test_invalid_queries_are_refused_on_the_exact_key(): void
    {
        $invalidQueries = [
            ['pay_period_id', ''],
            ['pay_period_id', '?pay_period_id='.self::MISSING_ID],
            ['date_to', '?date_from=2030-09-05&date_to=2030-09-01'],
            ['date_to', '?date_from=2030-09-01&date_to=2030-10-02'],
            ['date_from', '?date_from=09/01/2030&date_to=2030-09-02'],
            ['date_to', '?date_from=2030-09-01'],
        ];

        foreach ($invalidQueries as [$errorKey, $query]) {
            $this->withToken($this->hrToken)->getJson(self::DAILY_RECORDS_URL.$query)->assertUnprocessable()->assertJsonValidationErrors([$errorKey]);
        }

        $this->withToken($this->hrToken)->getJson(self::DAILY_RECORDS_URL.'?date_from=2030-09-01&date_to=2030-10-01')->assertOk();
    }

    public function test_records_of_a_period_in_payroll_are_marked_locked(): void
    {
        $openPeriod = $this->createPeriod();
        $this->createScheduledEmployee();

        $openResponse = $this->withToken($this->hrToken)->getJson(self::DAILY_RECORDS_URL.'?pay_period_id='.$openPeriod->id)->assertOk();
        $this->assertSame([false], array_values(array_unique(array_column($openResponse->json('employees.0.records'), 'is_locked'))));

        $openPeriod->forceFill(['status' => PayPeriod::STATUS_IN_PAYROLL])->save();

        $lockedResponse = $this->withToken($this->hrToken)->getJson(self::DAILY_RECORDS_URL.'?pay_period_id='.$openPeriod->id)->assertOk();
        $this->assertSame([true], array_values(array_unique(array_column($lockedResponse->json('employees.0.records'), 'is_locked'))));
        $this->assertCount(15, $lockedResponse->json('employees.0.records'));
        $this->assertSame(1, Employee::count());
    }
}
