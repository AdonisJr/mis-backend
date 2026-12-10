<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\GradeLevel;
use App\Models\SchoolYear;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentRequirement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithRequirements;
use Tests\TestCase;

class StudentRequirementChecklistTest extends TestCase
{
    use InteractsWithRequirements;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFeeFixtures();
    }

    public function test_student_without_enrollment_gets_only_the_all_level_types(): void
    {
        $allLevels = $this->createType(['code' => 'ALLV', 'display_order' => 1]);
        $gradeSevenOnly = $this->createType(['code' => 'G7', 'display_order' => 2]);
        $gradeSevenOnly->gradeLevels()->sync([$this->findGradeLevelId(self::GRADE_7)]);
        $student = Student::factory()->create();

        $checklistResponse = $this->fetchChecklist($student)->assertOk();

        $this->assertSame([$allLevels->code], $this->listTypeCodes($checklistResponse));
        $checklistResponse->assertJsonPath('student', ['id' => $student->id, 'admission_type' => 'new', 'grade_level' => null]);
    }

    public function test_new_and_transferee_students_get_their_own_types_plus_all(): void
    {
        $this->createType(['code' => 'ALLV', 'display_order' => 1]);
        $this->createType(['code' => 'NEWO', 'applies_to' => 'new', 'display_order' => 2]);
        $this->createType(['code' => 'TRNS', 'applies_to' => 'transferee', 'display_order' => 3]);

        $this->assertSame(['ALLV', 'NEWO'], $this->listTypeCodes($this->fetchChecklist(Student::factory()->create())->assertOk()));
        $this->assertSame(['ALLV', 'TRNS'], $this->listTypeCodes($this->fetchChecklist(Student::factory()->transferee()->create())->assertOk()));
    }

    public function test_returning_student_gets_only_the_all_types(): void
    {
        $this->createType(['code' => 'ALLV', 'display_order' => 1]);
        $this->createType(['code' => 'NEWO', 'applies_to' => 'new', 'display_order' => 2]);
        $this->createType(['code' => 'TRNS', 'applies_to' => 'transferee', 'display_order' => 3]);

        $this->assertSame(['ALLV'], $this->listTypeCodes($this->fetchChecklist(Student::factory()->returning()->create())->assertOk()));
    }

    public function test_current_enrollment_grade_selects_the_grade_level_types(): void
    {
        $gradeSeven = $this->createType(['code' => 'G7', 'display_order' => 1]);
        $gradeSeven->gradeLevels()->sync([$this->findGradeLevelId(self::GRADE_7)]);
        $gradeEight = $this->createType(['code' => 'G8', 'display_order' => 2]);
        $gradeEight->gradeLevels()->sync([$this->findGradeLevelId(self::GRADE_8)]);
        $student = Student::factory()->create();
        $this->enrollInGrade($student, self::GRADE_8);

        $checklistResponse = $this->fetchChecklist($student)->assertOk();

        $this->assertSame(['G8'], $this->listTypeCodes($checklistResponse));
        $checklistResponse->assertJsonPath('student.grade_level', ['id' => $this->findGradeLevelId(self::GRADE_8), 'name' => self::GRADE_8, 'stage' => GradeLevel::STAGE_JHS]);
    }

    public function test_without_a_current_enrollment_the_latest_listed_enrollment_decides(): void
    {
        foreach ([self::GRADE_7 => 'G7', self::GRADE_8 => 'G8', self::GRADE_9 => 'G9', self::GRADE_10 => 'G10'] as $gradeName => $typeCode) {
            $this->createType(['code' => $typeCode])->gradeLevels()->sync([$this->findGradeLevelId($gradeName)]);
        }

        $laterSchoolYear = SchoolYear::factory()->create(self::SCHOOL_YEAR_2031);
        $student = Student::factory()->create();
        $this->createEnrollmentIn($student, $this->schoolYear, self::GRADE_7, Enrollment::STATUS_COMPLETED);
        $this->createEnrollmentIn($student, $laterSchoolYear, self::GRADE_9, Enrollment::STATUS_COMPLETED);
        // a dropped row is ignored even when it is the newest
        $this->createEnrollmentIn($student, $laterSchoolYear, self::GRADE_10, Enrollment::STATUS_DROPPED);

        $this->assertSame(['G9'], $this->listTypeCodes($this->fetchChecklist($student)->assertOk()));
    }

    public function test_inactive_types_are_hidden(): void
    {
        $this->createType(['code' => 'SHOW', 'display_order' => 1]);
        $this->createType(['code' => 'HIDE', 'display_order' => 2, 'is_active' => false]);

        $this->assertSame(['SHOW'], $this->listTypeCodes($this->fetchChecklist(Student::factory()->create())->assertOk()));
    }

    public function test_untouched_items_default_to_pending_with_the_exact_item_shape(): void
    {
        $requirementType = $this->createType([...self::BAPTISMAL, 'description' => 'Proof', 'display_order' => 4]);
        $student = Student::factory()->create();

        $checklistResponse = $this->fetchChecklist($student)->assertOk();

        $item = $checklistResponse->json('requirements.0');
        $this->assertSame(self::ITEM_KEYS, array_keys($item));
        $this->assertSame(self::ITEM_TYPE_KEYS, array_keys($item['requirement_type']));
        $this->assertSame(
            ['id' => $requirementType->id, 'name' => 'Baptismal Certificate', 'code' => 'BAPT', 'description' => 'Proof', 'applies_to' => 'all', 'is_required' => true, 'display_order' => 4],
            $item['requirement_type'],
        );
        $this->assertSame(['pending', null, null, null, false, null, [], null], [$item['status'], $item['date_submitted'], $item['received_by'], $item['remarks'], $item['is_original'], $item['file'], $item['history'], $item['updated_at']]);
        $checklistResponse->assertJsonPath('incomplete_requirements_count', 1);
        $this->assertDatabaseCount('student_requirements', 0);
    }

    public function test_records_for_types_that_no_longer_apply_are_hidden_but_kept(): void
    {
        $requirementType = $this->createType(['code' => 'TRNS', 'applies_to' => 'transferee']);
        $student = Student::factory()->transferee()->create();
        $record = StudentRequirement::factory()->submitted()->create(['student_id' => $student->id, 'requirement_type_id' => $requirementType->id]);
        $this->fetchChecklist($student)->assertOk()->assertJsonPath('requirements.0.status', 'submitted');

        $student->update(['admission_type' => 'returning']);

        $this->assertSame([], $this->listTypeCodes($this->fetchChecklist($student)->assertOk()));
        $this->fetchChecklist($student)->assertJsonPath('incomplete_requirements_count', 0);
        $this->assertDatabaseHas('student_requirements', ['id' => $record->id]);
    }

    public function test_missing_student_returns_404(): void
    {
        $this->withToken($this->adminToken)->getJson(self::STUDENTS_URL.'/'.self::MISSING_ID.'/requirements')->assertNotFound();
    }

    public function test_items_follow_display_order_then_id(): void
    {
        $this->createType(['code' => 'LAST', 'display_order' => 9]);
        $this->createType(['code' => 'TIE1', 'display_order' => 2]);
        $this->createType(['code' => 'TIE2', 'display_order' => 2]);
        $this->createType(['code' => 'FRST', 'display_order' => 1]);

        $this->assertSame(['FRST', 'TIE1', 'TIE2', 'LAST'], $this->listTypeCodes($this->fetchChecklist(Student::factory()->create())->assertOk()));
    }

    private function fetchChecklist(Student $student): TestResponse
    {
        return $this->withToken($this->adminToken)->getJson($this->checklistUrl($student));
    }

    /**
     * @return list<string>
     */
    private function listTypeCodes(TestResponse $checklistResponse): array
    {
        return array_column(array_column($checklistResponse->json('requirements'), 'requirement_type'), 'code');
    }

    private function createEnrollmentIn(Student $student, SchoolYear $schoolYear, string $gradeName, string $status): Enrollment
    {
        $section = Section::factory()->jhs()->create(['school_year_id' => $schoolYear->id, 'grade_level_id' => $this->findGradeLevelId($gradeName)]);

        return Enrollment::factory()->create(['student_id' => $student->id, 'section_id' => $section->id, 'status' => $status]);
    }
}
