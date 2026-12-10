<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\RequirementType;
use App\Models\SchoolYear;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentRequirement;
use App\Models\Term;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithRequirements;
use Tests\TestCase;

class MissingRequirementsReportTest extends TestCase
{
    use InteractsWithRequirements;
    use RefreshDatabase;

    private RequirementType $birthType;

    private RequirementType $reportType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFeeFixtures();
        $this->birthType = $this->createType(['name' => 'Birth Certificate', 'code' => 'BIRTH', 'display_order' => 1]);
        $this->reportType = $this->createType(['name' => 'Report Card', 'code' => 'RCARD', 'display_order' => 2]);
    }

    public function test_rows_list_students_with_pending_required_items_in_the_exact_shape(): void
    {
        $abad = $this->createStudent('Abad', 'Zed');
        $abadEnrollment = $this->enrollInGrade($abad, self::GRADE_8);
        $this->createStudent('Cruz', 'Ana', ['admission_type' => 'transferee']);
        $complete = $this->createStudent('Bautista', 'Ben');
        $this->completeAll($complete);

        $reportResponse = $this->fetchReport()->assertOk();

        $rows = $reportResponse->json('missing_requirements.rows');
        $this->assertSame(['Abad', 'Cruz'], array_column(array_column($rows, 'student'), 'last_name'));
        $this->assertSame(self::ROW_KEYS, array_keys($rows[0]));
        $this->assertSame(['id', 'lrn', 'first_name', 'middle_name', 'last_name', 'admission_type'], array_keys($rows[0]['student']));
        $this->assertSame(
            [['id' => $this->birthType->id, 'name' => 'Birth Certificate', 'code' => 'BIRTH'], ['id' => $this->reportType->id, 'name' => 'Report Card', 'code' => 'RCARD']],
            $rows[0]['pending_requirements'],
        );
        $this->assertSame(2, $rows[0]['pending_count']);
        $this->assertSame($abadEnrollment->id, $rows[0]['enrollment']['id']);
        $this->assertSame(['id', 'section', 'grade_level', 'term'], array_keys($rows[0]['enrollment']));
        $this->assertSame(self::GRADE_8, $rows[0]['enrollment']['grade_level']['name']);
        $this->assertNull($rows[0]['enrollment']['term']);
        $this->assertNull($rows[1]['enrollment']);
        $this->assertSame('transferee', $rows[1]['student']['admission_type']);
    }

    public function test_defaults_echo_the_active_year_and_term(): void
    {
        $this->schoolYear->forceFill(['is_active' => true])->save();
        $activeTerm = Term::factory()->create(['school_year_id' => $this->schoolYear->id, 'term_number' => 1, 'is_active' => true]);

        $this->fetchReport()->assertOk()->assertJsonPath('missing_requirements.filters', [
            'school_year_id' => $this->schoolYear->id,
            'term_id' => $activeTerm->id,
            'grade_level_id' => null,
            'section_id' => null,
            'requirement_type_id' => null,
        ]);

        $this->schoolYear->forceFill(['is_active' => false])->save();
        $this->fetchReport()->assertOk()->assertJsonPath('missing_requirements.filters.school_year_id', null)->assertJsonPath('missing_requirements.filters.term_id', null);
    }

    public function test_year_and_term_filters_choose_the_period_enrollment(): void
    {
        $firstTerm = Term::factory()->create(['school_year_id' => $this->schoolYear->id, 'term_number' => 1]);
        $secondTerm = Term::factory()->create(['school_year_id' => $this->schoolYear->id, 'term_number' => 2]);
        $laterYear = SchoolYear::factory()->create(self::SCHOOL_YEAR_2031);
        $this->schoolYear->forceFill(['is_active' => true])->save();
        $student = $this->createStudent('Abad', 'Zed');
        $firstTermEnrollment = $this->createEnrollmentIn($student, $this->schoolYear, self::GRADE_11, $firstTerm);
        $secondTermEnrollment = $this->createEnrollmentIn($student, $this->schoolYear, self::GRADE_11, $secondTerm);

        $this->assertSame($firstTermEnrollment->id, $this->fetchReport(['term_id' => $firstTerm->id])->json('missing_requirements.rows.0.enrollment.id'));
        $this->assertSame($secondTermEnrollment->id, $this->fetchReport(['term_id' => $secondTerm->id])->json('missing_requirements.rows.0.enrollment.id'));
        $this->assertSame($secondTermEnrollment->id, $this->fetchReport(['school_year_id' => $this->schoolYear->id])->json('missing_requirements.rows.0.enrollment.id'));
        $laterYearResponse = $this->fetchReport(['school_year_id' => $laterYear->id])->assertOk();
        $this->assertNull($laterYearResponse->json('missing_requirements.rows.0.enrollment'));
        $laterYearResponse->assertJsonPath('missing_requirements.filters.school_year_id', $laterYear->id);
    }

    public function test_grade_filter_drops_students_with_no_enrollment_in_that_grade(): void
    {
        $gradeEight = $this->createStudent('Abad', 'Zed');
        $this->enrollInGrade($gradeEight, self::GRADE_8);
        $this->enrollInGrade($this->createStudent('Bautista', 'Ben'), self::GRADE_7);
        $this->createStudent('Cruz', 'Ana');

        $gradeResponse = $this->fetchReport(['grade_level_id' => $this->findGradeLevelId(self::GRADE_8)])->assertOk();

        $this->assertSame([$gradeEight->id], array_column(array_column($gradeResponse->json('missing_requirements.rows'), 'student'), 'id'));
        $gradeResponse->assertJsonPath('missing_requirements.filters.grade_level_id', $this->findGradeLevelId(self::GRADE_8));
    }

    public function test_section_filter_keeps_only_that_sections_students(): void
    {
        $this->schoolYear->forceFill(['is_active' => true])->save();
        $section = Section::factory()->jhs()->create(['school_year_id' => $this->schoolYear->id]);
        $otherSection = Section::factory()->jhs()->create(['school_year_id' => $this->schoolYear->id]);
        $inSection = $this->createStudent('Abad', 'Zed');
        Enrollment::factory()->create(['student_id' => $inSection->id, 'section_id' => $section->id]);
        Enrollment::factory()->create(['student_id' => $this->createStudent('Bautista', 'Ben')->id, 'section_id' => $otherSection->id]);

        $sectionResponse = $this->fetchReport(['section_id' => $section->id])->assertOk();

        $this->assertSame([$inSection->id], array_column(array_column($sectionResponse->json('missing_requirements.rows'), 'student'), 'id'));
        $this->assertSame($section->id, $sectionResponse->json('missing_requirements.rows.0.enrollment.section.id'));
    }

    public function test_type_filter_keeps_students_pending_on_that_type(): void
    {
        $missingBirth = $this->createStudent('Abad', 'Zed');
        $missingReport = $this->createStudent('Bautista', 'Ben');
        StudentRequirement::factory()->submitted()->create(['student_id' => $missingBirth->id, 'requirement_type_id' => $this->reportType->id]);
        StudentRequirement::factory()->submitted()->create(['student_id' => $missingReport->id, 'requirement_type_id' => $this->birthType->id]);

        $typeResponse = $this->fetchReport(['requirement_type_id' => $this->birthType->id])->assertOk();

        $this->assertSame([$missingBirth->id], array_column(array_column($typeResponse->json('missing_requirements.rows'), 'student'), 'id'));
        $typeResponse->assertJsonPath('missing_requirements.filters.requirement_type_id', $this->birthType->id);
    }

    public function test_optional_waived_and_submitted_items_are_not_reported(): void
    {
        $optionalType = $this->createType(['code' => 'OPTN', 'is_required' => false, 'display_order' => 3]);
        $student = $this->createStudent('Abad', 'Zed');
        StudentRequirement::factory()->waived()->create(['student_id' => $student->id, 'requirement_type_id' => $this->birthType->id]);
        StudentRequirement::factory()->submitted()->create(['student_id' => $student->id, 'requirement_type_id' => $this->reportType->id]);

        $this->assertSame([], $this->fetchReport()->assertOk()->json('missing_requirements.rows'));

        StudentRequirement::where('requirement_type_id', $this->reportType->id)->update(['status' => 'pending']);
        $reportRow = $this->fetchReport()->assertOk()->json('missing_requirements.rows.0');
        $this->assertSame(['RCARD'], array_column($reportRow['pending_requirements'], 'code'));
        $this->assertNotContains($optionalType->code, array_column($reportRow['pending_requirements'], 'code'));
    }

    public function test_invalid_ids_are_rejected(): void
    {
        foreach (['school_year_id', 'term_id', 'grade_level_id', 'section_id', 'requirement_type_id'] as $idFilter) {
            foreach ([self::MISSING_ID, 'abc', '1.5'] as $invalidId) {
                $this->fetchReport([$idFilter => $invalidId])->assertUnprocessable()->assertJsonValidationErrors([$idFilter]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $queryParams
     */
    private function fetchReport(array $queryParams = []): TestResponse
    {
        return $this->withToken($this->adminToken)->getJson(self::MISSING_REQUIREMENTS_URL.($queryParams ? '?'.http_build_query($queryParams) : ''));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createStudent(string $lastName, string $firstName, array $overrides = []): Student
    {
        return Student::factory()->create(['last_name' => $lastName, 'first_name' => $firstName, ...$overrides]);
    }

    private function completeAll(Student $student): void
    {
        foreach ([$this->birthType, $this->reportType] as $requirementType) {
            StudentRequirement::factory()->submitted()->create(['student_id' => $student->id, 'requirement_type_id' => $requirementType->id]);
        }
    }

    private function createEnrollmentIn(Student $student, SchoolYear $schoolYear, string $gradeName, Term $term): Enrollment
    {
        $section = Section::factory()->create(['school_year_id' => $schoolYear->id, 'grade_level_id' => $this->findGradeLevelId($gradeName)]);

        return Enrollment::factory()->create(['student_id' => $student->id, 'section_id' => $section->id, 'term_id' => $term->id]);
    }
}
