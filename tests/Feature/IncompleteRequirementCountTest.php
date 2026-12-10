<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentRequirement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithRequirements;
use Tests\TestCase;

class IncompleteRequirementCountTest extends TestCase
{
    use InteractsWithRequirements;
    use RefreshDatabase;

    private const ENROLLMENTS_URL = '/api/mis/enrollments';

    private const STUDENT_PAYLOAD = [
        'lrn' => '136512349902',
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

    public function test_list_counts_required_pending_items_only(): void
    {
        $student = Student::factory()->create();
        $this->createType(['code' => 'NOREC']);
        $pendingType = $this->createType(['code' => 'PEND']);
        $submittedType = $this->createType(['code' => 'SUBM']);
        $waivedType = $this->createType(['code' => 'WAIV']);
        $this->createType(['code' => 'OPTN', 'is_required' => false]);
        $this->createType(['code' => 'INAC', 'is_active' => false]);
        $this->createType(['code' => 'TRNS', 'applies_to' => 'transferee']);
        StudentRequirement::factory()->create(['student_id' => $student->id, 'requirement_type_id' => $pendingType->id]);
        StudentRequirement::factory()->submitted()->create(['student_id' => $student->id, 'requirement_type_id' => $submittedType->id]);
        StudentRequirement::factory()->waived()->create(['student_id' => $student->id, 'requirement_type_id' => $waivedType->id]);

        $listResponse = $this->withToken($this->adminToken)->getJson(self::STUDENTS_URL)->assertOk();

        $listResponse->assertJsonPath('students.0.incomplete_requirements_count', 2)->assertJsonPath('students.0.admission_type', 'new');
    }

    public function test_list_query_count_stays_flat(): void
    {
        $this->createType(['code' => 'REQA']);
        $this->createType(['code' => 'REQB', 'applies_to' => 'transferee']);
        // the first row is enrolled so the existing eager load of the current enrollment runs in both measurements
        $this->enrollInGrade(Student::factory()->create(), self::GRADE_7);

        DB::enableQueryLog();
        $this->withToken($this->adminToken)->getJson(self::STUDENTS_URL)->assertOk()->assertJsonCount(1, 'students');
        $singleRowCount = $this->countQueriesWithoutTokens();

        foreach (Student::factory()->count(2)->create() as $enrolledStudent) {
            $this->enrollInGrade($enrolledStudent, self::GRADE_8);
        }
        Student::factory()->transferee()->count(2)->create()->each(fn (Student $student) => StudentRequirement::factory()->submitted()->create(['student_id' => $student->id]));
        DB::flushQueryLog();
        $this->app['auth']->forgetGuards();
        $this->withToken($this->adminToken)->getJson(self::STUDENTS_URL)->assertOk()->assertJsonCount(5, 'students');

        $this->assertSame($singleRowCount, $this->countQueriesWithoutTokens());
    }

    public function test_create_and_update_responses_carry_the_count(): void
    {
        $this->createType(['code' => 'REQA']);

        $createdId = $this->withToken($this->adminToken)
            ->postJson(self::STUDENTS_URL, self::STUDENT_PAYLOAD)
            ->assertCreated()
            ->assertJsonPath('student.incomplete_requirements_count', 1)
            ->json('student.id');
        $this->withToken($this->adminToken)
            ->putJson(self::STUDENTS_URL.'/'.$createdId, self::STUDENT_PAYLOAD)
            ->assertOk()
            ->assertJsonPath('student.incomplete_requirements_count', 1);

        StudentRequirement::factory()->waived()->create(['student_id' => $createdId, 'requirement_type_id' => $this->createType(['code' => 'REQB'])->id]);
        $this->withToken($this->adminToken)
            ->putJson(self::STUDENTS_URL.'/'.$createdId, self::STUDENT_PAYLOAD)
            ->assertOk()
            ->assertJsonPath('student.incomplete_requirements_count', 1);
        $this->withToken($this->adminToken)
            ->deleteJson(self::STUDENTS_URL.'/rfid/'.$createdId)
            ->assertOk()
            ->assertJsonPath('student.incomplete_requirements_count', 1);
    }

    public function test_enrollment_list_carries_the_nested_count(): void
    {
        $this->createType(['code' => 'REQA']);
        $this->createType(['code' => 'REQB']);
        $student = Student::factory()->create();
        $enrollment = $this->enrollInGrade($student, self::GRADE_8);

        $listResponse = $this->fetchEnrollmentList()->assertOk();

        $listResponse->assertJsonPath('enrollments.0.id', $enrollment->id)->assertJsonPath('enrollments.0.student.incomplete_requirements_count', 2);
        $this->assertSame(['id', 'lrn', 'first_name', 'middle_name', 'last_name', 'incomplete_requirements_count'], array_keys($listResponse->json('enrollments.0.student')));
    }

    public function test_enrollment_list_query_count_stays_flat(): void
    {
        $this->createType(['code' => 'REQA']);
        $this->enrollInGrade(Student::factory()->create(), self::GRADE_8);

        DB::enableQueryLog();
        $this->fetchEnrollmentList()->assertOk()->assertJsonCount(1, 'enrollments');
        $singleRowCount = $this->countQueriesWithoutTokens();

        foreach (Student::factory()->count(3)->create() as $student) {
            $this->enrollInGrade($student, self::GRADE_7);
            StudentRequirement::factory()->submitted()->create(['student_id' => $student->id]);
        }
        DB::flushQueryLog();
        $this->app['auth']->forgetGuards();
        $this->fetchEnrollmentList()->assertOk()->assertJsonCount(4, 'enrollments');

        $this->assertSame($singleRowCount, $this->countQueriesWithoutTokens());
    }

    public function test_enroll_succeeds_with_missing_requirements(): void
    {
        $this->createType(['code' => 'REQA']);
        $this->createType(['code' => 'REQB']);
        $student = Student::factory()->create();
        $this->schoolYear->forceFill(['is_active' => true])->save();
        $section = Section::factory()->jhs()->create(['school_year_id' => $this->schoolYear->id]);

        $this->postEnrollment($student, $section)->assertCreated();

        $this->assertSame(1, Enrollment::count());
    }

    public function test_enroll_response_student_summary_has_no_count_key(): void
    {
        $this->createType(['code' => 'REQA']);
        $student = Student::factory()->create();
        $this->schoolYear->forceFill(['is_active' => true])->save();
        $section = Section::factory()->jhs()->create(['school_year_id' => $this->schoolYear->id]);

        $enrollResponse = $this->postEnrollment($student, $section)->assertCreated();

        $this->assertSame(['id', 'lrn', 'first_name', 'middle_name', 'last_name'], array_keys($enrollResponse->json('enrollment.student')));
    }

    private function fetchEnrollmentList(): TestResponse
    {
        return $this->withToken($this->adminToken)->getJson(self::ENROLLMENTS_URL.'?school_year_id='.$this->schoolYear->id);
    }

    private function postEnrollment(Student $student, Section $section): TestResponse
    {
        return $this->withToken($this->adminToken)->postJson(self::ENROLLMENTS_URL, ['student_id' => $student->id, 'section_id' => $section->id]);
    }
}
