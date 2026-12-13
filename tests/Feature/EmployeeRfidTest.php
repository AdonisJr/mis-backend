<?php

namespace Tests\Feature;

use App\Http\Controllers\HrEmployeeController;
use App\Http\Requests\UpdateEmployeeRfidRequest;
use App\Http\Requests\UpdateStudentRfidRequest;
use App\Models\Employee;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\InteractsWithTimekeeping;
use Tests\TestCase;

class EmployeeRfidTest extends TestCase
{
    use InteractsWithTimekeeping;
    use RefreshDatabase;

    private const EMPLOYEE_UID = '04:A1:B2:C3:D4';

    private const OTHER_UID = '04:A1:B2:C3:D5';

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employee = Employee::factory()->create(['first_name' => 'Lorna', 'last_name' => 'Reyes']);
    }

    private function buildRfidUrl(Employee $employee): string
    {
        return self::HR_EMPLOYEES_URL.'/'.$employee->id.'/rfid';
    }

    public function test_assign_trims_and_upper_cases_the_uid_and_returns_the_row_with_rfid(): void
    {
        $assignResponse = $this->withToken($this->hrToken)->putJson($this->buildRfidUrl($this->employee), ['rfid' => '  04:a1:b2:c3:d4 '])->assertOk();

        $this->assertSame(self::EMPLOYEE_ROW_KEYS, array_keys($assignResponse->json('employee')));
        $assignResponse->assertJsonPath('employee.rfid', self::EMPLOYEE_UID)->assertJsonPath('employee.id', $this->employee->id);
        $this->assertSame(self::EMPLOYEE_UID, $this->employee->fresh()->rfid);
    }

    public function test_the_same_card_is_a_no_op_and_a_new_card_replaces_the_old_one(): void
    {
        $this->employee->forceFill(['rfid' => self::EMPLOYEE_UID])->save();

        $this->withToken($this->hrToken)->putJson($this->buildRfidUrl($this->employee), ['rfid' => self::EMPLOYEE_UID])->assertOk()->assertJsonPath('employee.rfid', self::EMPLOYEE_UID);
        $this->withToken($this->hrToken)->putJson($this->buildRfidUrl($this->employee), ['rfid' => self::OTHER_UID])->assertOk()->assertJsonPath('employee.rfid', self::OTHER_UID);

        $this->assertSame(self::OTHER_UID, $this->employee->fresh()->rfid);
    }

    public function test_unassign_clears_the_card_also_for_a_separated_employee(): void
    {
        $this->employee->forceFill(['rfid' => self::EMPLOYEE_UID])->save();
        $this->withToken($this->hrToken)->deleteJson($this->buildRfidUrl($this->employee))->assertOk()->assertJsonPath('employee.rfid', null);

        $separatedEmployee = Employee::factory()->separated()->create(['rfid' => self::OTHER_UID]);
        $this->withToken($this->hrToken)->deleteJson($this->buildRfidUrl($separatedEmployee))->assertOk()->assertJsonPath('employee.rfid', null);

        $this->assertNull($this->employee->fresh()->rfid);
        $this->assertNull($separatedEmployee->fresh()->rfid);
    }

    public function test_a_uid_of_another_employee_is_refused_with_that_employees_name_and_number(): void
    {
        $holder = Employee::factory()->create(['rfid' => self::EMPLOYEE_UID, 'first_name' => 'Ana', 'last_name' => 'Cruz']);

        $this->withToken($this->hrToken)->putJson($this->buildRfidUrl($this->employee), ['rfid' => self::EMPLOYEE_UID])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rfid'])
            ->assertJsonPath('errors.rfid.0', sprintf(UpdateEmployeeRfidRequest::CARD_TAKEN_MESSAGE, 'Ana', 'Cruz', $holder->employee_no));

        $this->assertNull($this->employee->fresh()->rfid);
    }

    public function test_a_uid_of_a_student_is_refused_with_the_student_message(): void
    {
        $student = Student::factory()->create(['rfid' => self::EMPLOYEE_UID]);

        $this->withToken($this->hrToken)->putJson($this->buildRfidUrl($this->employee), ['rfid' => self::EMPLOYEE_UID])
            ->assertUnprocessable()
            ->assertJsonPath('errors.rfid.0', sprintf(UpdateStudentRfidRequest::CARD_TAKEN_MESSAGE, $student->buildFullName(), $student->lrn));

        $this->assertNull($this->employee->fresh()->rfid);
    }

    public function test_a_separated_employee_cannot_be_assigned_a_card(): void
    {
        $separatedEmployee = Employee::factory()->separated()->create();

        $this->withToken($this->hrToken)->putJson($this->buildRfidUrl($separatedEmployee), ['rfid' => self::EMPLOYEE_UID])
            ->assertUnprocessable()
            ->assertExactJson(['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE]);

        $this->assertNull($separatedEmployee->fresh()->rfid);
    }

    public function test_assign_rejects_invalid_uids(): void
    {
        foreach ([[], ['rfid' => null], ['rfid' => ['x']], ['rfid' => '   '], ['rfid' => Str::repeat('A', 256)]] as $invalidBody) {
            $this->withToken($this->hrToken)->putJson($this->buildRfidUrl($this->employee), $invalidBody)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['rfid']);
        }

        $this->assertNull($this->employee->fresh()->rfid);
    }

    public function test_an_unknown_employee_is_a_404_on_assign_and_unassign(): void
    {
        $missingUrl = self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/rfid';

        $this->withToken($this->hrToken)->putJson($missingUrl, ['rfid' => self::EMPLOYEE_UID])->assertNotFound();
        $this->withToken($this->hrToken)->deleteJson($missingUrl)->assertNotFound();
    }
}
