<?php

namespace Tests\Feature;

use App\Http\Controllers\HrEmployeeController;
use App\Http\Controllers\PayScheduleController;
use App\Http\Requests\AssignEmployeePayScheduleRequest;
use App\Models\Employee;
use App\Models\PaySchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\InteractsWithPayrollSetup;
use Tests\TestCase;

class EmployeePayScheduleTest extends TestCase
{
    use InteractsWithPayrollSetup;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    private function buildAssignmentsUrl(Employee $employee): string
    {
        return self::HR_EMPLOYEES_URL.'/'.$employee->id.'/pay-schedules';
    }

    public function test_a_new_hire_is_assigned_the_default_schedule_even_after_it_was_renamed(): void
    {
        $defaultSchedule = $this->findSeededSchedule();
        $firstHireId = $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload())->assertCreated()->json('employee.id');

        $firstAssignment = Employee::findOrFail($firstHireId)->payScheduleAssignments()->get();
        $this->assertCount(1, $firstAssignment);
        $this->assertSame([$defaultSchedule->id, '2020-01-15'], [$firstAssignment->first()->pay_schedule_id, $firstAssignment->first()->effective_from->toDateString()]);

        $this->withToken($this->hrToken)
            ->putJson(self::PAY_SCHEDULES_URL.'/'.$defaultSchedule->id, ['name' => 'Renamed default', 'frequency' => 'semi_monthly', 'first_cutoff_end_day' => 15])
            ->assertOk()
            ->assertJsonPath('pay_schedule.is_default', true);
        $secondHireId = $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload(['hire_date' => '2021-06-01', 'regularization_date' => null, 'last_name' => 'Reyes']))->assertCreated()->json('employee.id');

        $secondAssignment = Employee::findOrFail($secondHireId)->payScheduleAssignments()->first();
        $this->assertSame([$defaultSchedule->id, '2021-06-01'], [$secondAssignment->pay_schedule_id, $secondAssignment->effective_from->toDateString()]);
    }

    public function test_the_default_schedule_cannot_be_deactivated_or_deleted(): void
    {
        $defaultUrl = self::PAY_SCHEDULES_URL.'/'.$this->findSeededSchedule()->id;
        $lockedBody = ['message' => PayScheduleController::DEFAULT_LOCKED_MESSAGE];

        $this->withToken($this->hrToken)->putJson($defaultUrl.'/deactivate')->assertUnprocessable()->assertExactJson($lockedBody);
        $this->withToken($this->hrToken)->deleteJson($defaultUrl)->assertUnprocessable()->assertExactJson($lockedBody);

        $this->assertTrue($this->findSeededSchedule()->is_active);
    }

    public function test_list_returns_the_history_newest_first_with_the_current_assignment(): void
    {
        $employee = Employee::factory()->create();
        $weeklySchedule = PaySchedule::factory()->weekly()->create();
        $employee->payScheduleAssignments()->create(['pay_schedule_id' => $this->findSeededSchedule()->id, 'effective_from' => '2020-01-01']);
        $employee->payScheduleAssignments()->create(['pay_schedule_id' => $weeklySchedule->id, 'effective_from' => '2021-01-01']);

        $listResponse = $this->withToken($this->hrToken)->getJson($this->buildAssignmentsUrl($employee))->assertOk();

        $this->assertSame(['pay_schedule_assignments', 'current_assignment'], array_keys($listResponse->json()));
        $this->assertSame(self::ASSIGNMENT_KEYS, array_keys($listResponse->json('pay_schedule_assignments.0')));
        $this->assertSame(['2021-01-01', '2020-01-01'], array_column($listResponse->json('pay_schedule_assignments'), 'effective_from'));
        $this->assertSame(['id', 'name', 'frequency'], array_keys($listResponse->json('pay_schedule_assignments.0.pay_schedule')));
        $listResponse->assertJsonPath('current_assignment.pay_schedule.id', $weeklySchedule->id);
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/pay-schedules')->assertNotFound();
    }

    public function test_assigning_a_schedule_switches_on_its_effective_date(): void
    {
        $oldSchedule = $this->findSeededSchedule();
        $newSchedule = PaySchedule::factory()->monthly()->create();
        $employee = $this->createAssignedEmployee($oldSchedule);

        $assignResponse = $this->withToken($this->hrToken)
            ->postJson($this->buildAssignmentsUrl($employee), ['pay_schedule_id' => $newSchedule->id, 'effective_from' => '2027-03-01'])
            ->assertCreated();

        $this->assertSame(['pay_schedule_assignment', 'current_assignment'], array_keys($assignResponse->json()));
        $assignResponse->assertJsonPath('pay_schedule_assignment.pay_schedule.id', $newSchedule->id)->assertJsonPath('pay_schedule_assignment.effective_from', '2027-03-01');
        $this->assertSame($oldSchedule->id, $employee->findPayScheduleAssignmentOn(CarbonImmutable::parse('2027-02-28'))->pay_schedule_id);
        $this->assertSame($newSchedule->id, $employee->findPayScheduleAssignmentOn(CarbonImmutable::parse('2027-03-01'))->pay_schedule_id);
    }

    public function test_an_effective_date_not_after_the_latest_assignment_is_rejected(): void
    {
        $employee = $this->createAssignedEmployee($this->findSeededSchedule());
        $newSchedule = PaySchedule::factory()->monthly()->create();

        foreach (['2020-01-01', '2019-12-31'] as $staleDate) {
            $this->withToken($this->hrToken)
                ->postJson($this->buildAssignmentsUrl($employee), ['pay_schedule_id' => $newSchedule->id, 'effective_from' => $staleDate])
                ->assertUnprocessable()
                ->assertJsonPath('errors.effective_from.0', AssignEmployeePayScheduleRequest::EFFECTIVE_FROM_MESSAGE);
        }

        $this->assertSame(1, $employee->payScheduleAssignments()->count());
    }

    public function test_an_inactive_schedule_cannot_be_assigned(): void
    {
        $employee = $this->createAssignedEmployee($this->findSeededSchedule());
        $inactiveSchedule = PaySchedule::factory()->inactive()->create();

        $this->withToken($this->hrToken)
            ->postJson($this->buildAssignmentsUrl($employee), ['pay_schedule_id' => $inactiveSchedule->id, 'effective_from' => '2027-03-01'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.pay_schedule_id.0', AssignEmployeePayScheduleRequest::INACTIVE_SCHEDULE_MESSAGE);
    }

    public function test_a_separated_employee_cannot_get_a_new_assignment(): void
    {
        $separatedEmployee = Employee::factory()->separated()->create();
        $newSchedule = PaySchedule::factory()->monthly()->create();

        $this->withToken($this->hrToken)
            ->postJson($this->buildAssignmentsUrl($separatedEmployee), ['pay_schedule_id' => $newSchedule->id, 'effective_from' => '2027-03-01'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE]);

        $this->assertSame(0, $separatedEmployee->payScheduleAssignments()->count());
    }

    public function test_a_schedule_deactivated_after_the_request_check_is_refused_under_the_lock(): void
    {
        $employee = $this->createAssignedEmployee($this->findSeededSchedule());
        $racedSchedule = PaySchedule::factory()->monthly()->create();
        $isRaced = false;
        // deactivates the schedule right after the request-level active check ran, like a concurrent request would
        DB::listen(function ($query) use (&$isRaced, $racedSchedule) {
            if ($isRaced || ! str_contains($query->sql, 'pay_schedules') || ! str_contains($query->sql, 'is_active')) {
                return;
            }

            $isRaced = true;
            DB::table('pay_schedules')->where('id', $racedSchedule->id)->update(['is_active' => false]);
        });

        $this->withToken($this->hrToken)
            ->postJson($this->buildAssignmentsUrl($employee), ['pay_schedule_id' => $racedSchedule->id, 'effective_from' => '2027-03-01'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.pay_schedule_id.0', AssignEmployeePayScheduleRequest::INACTIVE_SCHEDULE_MESSAGE);

        $this->assertTrue($isRaced);
        $this->assertSame(1, $employee->payScheduleAssignments()->count());
    }

    public function test_assign_rejects_invalid_fields_and_a_missing_employee(): void
    {
        $employee = $this->createAssignedEmployee($this->findSeededSchedule());
        $scheduleId = PaySchedule::factory()->monthly()->create()->id;
        $invalidCases = [
            'empty body' => [[], 'pay_schedule_id'],
            'text schedule' => [['pay_schedule_id' => 'abc', 'effective_from' => '2027-03-01'], 'pay_schedule_id'],
            'unknown schedule' => [['pay_schedule_id' => self::MISSING_ID, 'effective_from' => '2027-03-01'], 'pay_schedule_id'],
            'missing date' => [['pay_schedule_id' => $scheduleId], 'effective_from'],
            'bad date' => [['pay_schedule_id' => $scheduleId, 'effective_from' => '2027-13-01'], 'effective_from'],
            'slash date' => [['pay_schedule_id' => $scheduleId, 'effective_from' => '03/01/2027'], 'effective_from'],
        ];

        foreach ($invalidCases as $caseName => [$payload, $errorKey]) {
            $this->withToken($this->hrToken)->postJson($this->buildAssignmentsUrl($employee), $payload)->assertUnprocessable()->assertJsonValidationErrors($errorKey);
            $this->assertSame(1, $employee->payScheduleAssignments()->count(), $caseName);
        }

        $this->withToken($this->hrToken)
            ->postJson(self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/pay-schedules', ['pay_schedule_id' => $scheduleId, 'effective_from' => '2027-03-01'])
            ->assertNotFound();
    }
}
