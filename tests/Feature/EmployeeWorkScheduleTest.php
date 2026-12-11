<?php

namespace Tests\Feature;

use App\Http\Controllers\HrEmployeeController;
use App\Http\Requests\AssignEmployeeWorkScheduleRequest;
use App\Models\Employee;
use App\Models\WorkSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithTimekeeping;
use Tests\TestCase;

class EmployeeWorkScheduleTest extends TestCase
{
    use InteractsWithTimekeeping;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function buildAssignmentsUrl(Employee $employee): string
    {
        return self::HR_EMPLOYEES_URL.'/'.$employee->id.'/work-schedules';
    }

    public function test_a_new_hire_is_assigned_the_default_schedule_from_the_hire_date(): void
    {
        $hireId = $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload())->assertCreated()->json('employee.id');

        $assignments = Employee::findOrFail($hireId)->workScheduleAssignments()->get();

        $this->assertCount(1, $assignments);
        $this->assertSame([WorkSchedule::findDefault()->id, '2020-01-15'], [$assignments->first()->work_schedule_id, $assignments->first()->effective_from->toDateString()]);
    }

    public function test_list_returns_the_history_newest_first_with_the_current_assignment(): void
    {
        $employee = $this->createScheduledEmployee();
        $nightSchedule = WorkSchedule::factory()->create();
        $employee->workScheduleAssignments()->create(['work_schedule_id' => $nightSchedule->id, 'effective_from' => '2030-01-01']);

        $listResponse = $this->withToken($this->hrToken)->getJson($this->buildAssignmentsUrl($employee))->assertOk();

        $this->assertSame(['work_schedule_assignments', 'current_assignment'], array_keys($listResponse->json()));
        $this->assertSame(self::WORK_ASSIGNMENT_KEYS, array_keys($listResponse->json('current_assignment')));
        $this->assertSame(['2030-01-01', '2020-01-01'], array_column($listResponse->json('work_schedule_assignments'), 'effective_from'));
        $listResponse->assertJsonPath('current_assignment.work_schedule', ['id' => $nightSchedule->id, 'name' => $nightSchedule->name]);
    }

    public function test_assign_creates_the_assignment_and_switches_on_the_effective_date(): void
    {
        $employee = $this->createScheduledEmployee();
        $nightSchedule = WorkSchedule::factory()->create();

        $assignResponse = $this->withToken($this->hrToken)
            ->postJson($this->buildAssignmentsUrl($employee), ['work_schedule_id' => $nightSchedule->id, 'effective_from' => '2030-09-10'])
            ->assertCreated();

        $this->assertSame(['work_schedule_assignment', 'current_assignment'], array_keys($assignResponse->json()));
        $this->assertSame(self::WORK_ASSIGNMENT_KEYS, array_keys($assignResponse->json('work_schedule_assignment')));
        $this->assertSame(WorkSchedule::findDefault()->id, $employee->findWorkScheduleAssignmentOn(CarbonImmutable::parse('2030-09-09'))->work_schedule_id);
        $this->assertSame($nightSchedule->id, $employee->findWorkScheduleAssignmentOn(CarbonImmutable::parse('2030-09-10'))->work_schedule_id);
    }

    public function test_an_effective_date_not_after_the_latest_and_an_inactive_schedule_are_refused(): void
    {
        $employee = $this->createScheduledEmployee();
        $nightSchedule = WorkSchedule::factory()->create();
        $inactiveSchedule = WorkSchedule::factory()->inactive()->create();

        $this->withToken($this->hrToken)->postJson($this->buildAssignmentsUrl($employee), ['work_schedule_id' => $nightSchedule->id, 'effective_from' => '2020-01-01'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.effective_from.0', AssignEmployeeWorkScheduleRequest::EFFECTIVE_FROM_MESSAGE);
        $this->withToken($this->hrToken)->postJson($this->buildAssignmentsUrl($employee), ['work_schedule_id' => $inactiveSchedule->id, 'effective_from' => '2030-09-10'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.work_schedule_id.0', AssignEmployeeWorkScheduleRequest::INACTIVE_SCHEDULE_MESSAGE);

        $this->assertSame(1, $employee->workScheduleAssignments()->count());
    }

    public function test_a_separated_employee_cannot_be_assigned_a_schedule(): void
    {
        $separatedEmployee = $this->createScheduledEmployee(['employment_status' => Employee::STATUS_SEPARATED, 'separation_date' => '2024-03-31']);
        $nightSchedule = WorkSchedule::factory()->create();

        $this->withToken($this->hrToken)->postJson($this->buildAssignmentsUrl($separatedEmployee), ['work_schedule_id' => $nightSchedule->id, 'effective_from' => '2030-09-10'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE]);

        $this->assertSame(1, $separatedEmployee->workScheduleAssignments()->count());
    }

    public function test_assign_rejects_invalid_fields_and_unknown_employees_are_a_404(): void
    {
        $employee = $this->createScheduledEmployee();
        $invalidBodies = [
            'work_schedule_id' => ['work_schedule_id' => self::MISSING_ID, 'effective_from' => '2030-09-10'],
            'effective_from' => ['work_schedule_id' => WorkSchedule::findDefault()->id, 'effective_from' => '10/09/2030'],
        ];

        foreach ($invalidBodies as $errorKey => $invalidBody) {
            $this->withToken($this->hrToken)->postJson($this->buildAssignmentsUrl($employee), $invalidBody)->assertUnprocessable()->assertJsonValidationErrors([$errorKey]);
        }

        $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/work-schedules', ['work_schedule_id' => WorkSchedule::findDefault()->id, 'effective_from' => '2030-09-10'])->assertNotFound();
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/work-schedules')->assertNotFound();
    }
}
