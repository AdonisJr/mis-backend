<?php

namespace Tests\Feature;

use App\Http\Requests\UpdateEmployeeRfidRequest;
use App\Http\Requests\UpdateStudentRfidRequest;
use App\Models\Employee;
use App\Models\Student;
use App\Support\RfidCardRegistry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Concerns\InteractsWithTimekeeping;
use Tests\TestCase;

class RfidUniquenessTest extends TestCase
{
    use InteractsWithTimekeeping;
    use RefreshDatabase;

    private const EMPLOYEE_UID = '04:A1:B2:C3:D4';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    public function test_a_student_assignment_refuses_the_uid_of_an_employee(): void
    {
        $holder = Employee::factory()->create(['rfid' => self::EMPLOYEE_UID, 'first_name' => 'Ana', 'last_name' => 'Cruz']);
        $student = Student::factory()->create();

        $this->withToken($this->createAdminToken())->putJson('/api/mis/students/rfid/'.$student->id, ['rfid' => self::EMPLOYEE_UID])
            ->assertUnprocessable()
            ->assertJsonPath('errors.rfid.0', sprintf(UpdateEmployeeRfidRequest::CARD_TAKEN_MESSAGE, 'Ana', 'Cruz', $holder->employee_no));

        $this->assertNull($student->fresh()->rfid);
    }

    public function test_an_employee_assignment_refuses_the_uid_of_a_student_given_in_lower_case(): void
    {
        $student = Student::factory()->create(['rfid' => self::EMPLOYEE_UID]);
        $employee = Employee::factory()->create();

        $this->withToken($this->hrToken)->putJson(self::HR_EMPLOYEES_URL.'/'.$employee->id.'/rfid', ['rfid' => strtolower(self::EMPLOYEE_UID)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.rfid.0', sprintf(UpdateStudentRfidRequest::CARD_TAKEN_MESSAGE, $student->buildFullName(), $student->lrn));

        $this->assertNull($employee->fresh()->rfid);
    }

    public function test_find_taken_message_covers_both_directions_and_is_null_for_the_owner_itself(): void
    {
        $student = Student::factory()->create(['rfid' => self::EMPLOYEE_UID]);
        $registry = new RfidCardRegistry(self::EMPLOYEE_UID);

        $this->assertNull($registry->findTakenMessage(Student::class, $student->id));
        $this->assertSame(sprintf(UpdateStudentRfidRequest::CARD_TAKEN_MESSAGE, $student->buildFullName(), $student->lrn), $registry->findTakenMessage(Employee::class, 1));

        $student->forceFill(['rfid' => null])->save();
        $employee = Employee::factory()->create(['rfid' => self::EMPLOYEE_UID]);

        $this->assertNull($registry->findTakenMessage(Employee::class, $employee->id));
        $this->assertSame(sprintf(UpdateEmployeeRfidRequest::CARD_TAKEN_MESSAGE, $employee->first_name, $employee->last_name, $employee->employee_no), $registry->findTakenMessage(Student::class, $student->id));
    }

    public function test_assign_to_re_checks_under_the_lock_when_the_holder_is_written_after_validation(): void
    {
        $employee = Employee::factory()->create();
        $registry = new RfidCardRegistry(self::EMPLOYEE_UID);
        $this->assertNull($registry->findTakenMessage(Employee::class, $employee->id));

        DB::table('students')->insert([...Student::factory()->raw(), 'rfid' => self::EMPLOYEE_UID, 'created_at' => now(), 'updated_at' => now()]);

        try {
            $registry->assignTo($employee);
            $this->fail('the card of the student must be refused');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('rfid', $exception->errors());
        }

        $this->assertNull($employee->fresh()->rfid);
    }

    public function test_repeated_assignments_leave_one_never_incremented_mutex_row(): void
    {
        $firstEmployee = Employee::factory()->create();
        $secondEmployee = Employee::factory()->create();
        $student = Student::factory()->create();

        (new RfidCardRegistry(self::EMPLOYEE_UID))->assignTo($firstEmployee);
        (new RfidCardRegistry('04:A1:B2:C3:D5'))->assignTo($secondEmployee);
        (new RfidCardRegistry('04:A1:B2:C3:D6'))->assignTo($student);

        $mutexRows = DB::table('receipt_counters')->where('series', RfidCardRegistry::LOCK_SERIES)->get();
        $this->assertCount(1, $mutexRows);
        $this->assertSame(0, (int) $mutexRows->first()->last_number);
        $this->assertSame('04:A1:B2:C3:D6', $student->fresh()->rfid);
    }

    public function test_the_unique_index_rejects_a_forced_duplicate_on_employees(): void
    {
        Employee::factory()->create(['rfid' => self::EMPLOYEE_UID]);
        $secondEmployee = Employee::factory()->create();

        $this->expectException(UniqueConstraintViolationException::class);

        $secondEmployee->forceFill(['rfid' => self::EMPLOYEE_UID])->save();
    }
}
