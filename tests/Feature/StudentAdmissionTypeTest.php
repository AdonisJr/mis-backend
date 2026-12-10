<?php

namespace Tests\Feature;

use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\InteractsWithRequirements;
use Tests\TestCase;

class StudentAdmissionTypeTest extends TestCase
{
    use InteractsWithRequirements;
    use RefreshDatabase;

    private const NEW_STUDENT = [
        'lrn' => '136512349901',
        'first_name' => 'Rina',
        'middle_name' => null,
        'last_name' => 'Santos',
        'birth_date' => '2012-04-05',
        'gender' => 'female',
        'address' => null,
        'contact' => null,
        'guardian_name' => 'Maria Santos',
        'guardian_relationship' => 'Mother',
        'guardian_contact' => '09171234567',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFeeFixtures();
    }

    public function test_the_column_defaults_to_new(): void
    {
        $this->assertTrue(Schema::hasColumn('students', 'admission_type'));
        $this->assertSame('new', Student::factory()->create()->fresh()->admission_type);
        $this->assertSame('new', (new Student)->admission_type);
    }

    public function test_create_without_an_admission_type_stores_new(): void
    {
        $this->withToken($this->adminToken)
            ->postJson(self::STUDENTS_URL, self::NEW_STUDENT)
            ->assertCreated()
            ->assertJsonPath('student.admission_type', 'new')
            ->assertJsonPath('student.incomplete_requirements_count', 0);
        $this->assertDatabaseHas('students', ['lrn' => self::NEW_STUDENT['lrn'], 'admission_type' => 'new']);
    }

    public function test_create_and_update_accept_each_admission_type(): void
    {
        $createdId = $this->withToken($this->adminToken)
            ->postJson(self::STUDENTS_URL, [...self::NEW_STUDENT, 'admission_type' => 'transferee'])
            ->assertCreated()
            ->assertJsonPath('student.admission_type', 'transferee')
            ->json('student.id');

        $this->withToken($this->adminToken)
            ->putJson(self::STUDENTS_URL.'/'.$createdId, [...self::NEW_STUDENT, 'admission_type' => 'returning'])
            ->assertOk()
            ->assertJsonPath('student.admission_type', 'returning');
        $this->assertSame('returning', Student::find($createdId)->admission_type);
    }

    public function test_update_without_an_admission_type_keeps_the_stored_value(): void
    {
        $student = Student::factory()->transferee()->create(['lrn' => self::NEW_STUDENT['lrn']]);

        $this->withToken($this->adminToken)
            ->putJson(self::STUDENTS_URL.'/'.$student->id, self::NEW_STUDENT)
            ->assertOk()
            ->assertJsonPath('student.admission_type', 'transferee');
        $this->assertSame('transferee', $student->fresh()->admission_type);
    }

    public function test_an_invalid_admission_type_is_rejected(): void
    {
        foreach (['readmitted', 'NEW', '', ['new']] as $invalidType) {
            $this->withToken($this->adminToken)
                ->postJson(self::STUDENTS_URL, [...self::NEW_STUDENT, 'admission_type' => $invalidType])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['admission_type']);
        }

        $this->assertDatabaseCount('students', 0);
    }
}
