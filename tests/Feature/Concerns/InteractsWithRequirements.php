<?php

namespace Tests\Feature\Concerns;

use App\Models\Enrollment;
use App\Models\GradeLevel;
use App\Models\RequirementType;
use App\Models\Section;
use App\Models\Student;
use Illuminate\Support\Facades\DB;

trait InteractsWithRequirements
{
    use InteractsWithRooms;

    private const REQUIREMENT_TYPES_URL = '/api/mis/requirement-types';

    private const STUDENTS_URL = '/api/mis/students';

    private const MISSING_REQUIREMENTS_URL = '/api/mis/reports/missing-requirements';

    private const GRADE_9 = 'Grade 9';

    private const GRADE_10 = 'Grade 10';

    private const BAPTISMAL = ['name' => 'Baptismal Certificate', 'code' => 'BAPT'];

    private const MEDICAL = ['name' => 'Medical Certificate', 'code' => 'MED'];

    private const NOT_APPLICABLE_BODY = ['message' => 'The requirement does not apply to this student.'];

    private const NO_FILE_BODY = ['message' => 'No file is attached to this requirement.'];

    private const TYPE_KEYS = [
        'id', 'name', 'code', 'description', 'applies_to', 'grade_levels', 'is_required', 'is_active',
        'display_order', 'is_used', 'created_at', 'updated_at',
    ];

    private const ITEM_KEYS = [
        'requirement_type', 'status', 'date_submitted', 'received_by', 'remarks', 'is_original', 'file', 'history', 'updated_at',
    ];

    private const ITEM_TYPE_KEYS = ['id', 'name', 'code', 'description', 'applies_to', 'is_required', 'display_order'];

    private const ROW_KEYS = ['student', 'enrollment', 'pending_requirements', 'pending_count'];

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createType(array $overrides = []): RequirementType
    {
        return RequirementType::factory()->create($overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildTypePayload(array $overrides = []): array
    {
        return [
            ...self::BAPTISMAL,
            'description' => 'Proof of baptism',
            'applies_to' => RequirementType::APPLIES_TO_ALL,
            'grade_level_ids' => [],
            'is_required' => true,
            'display_order' => 7,
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildItemPayload(array $overrides = []): array
    {
        return ['status' => 'pending', 'date_submitted' => null, 'remarks' => null, 'is_original' => false, ...$overrides];
    }

    private function itemUrl(Student $student, RequirementType $requirementType, string $suffix = ''): string
    {
        return self::STUDENTS_URL.'/'.$student->id.'/requirements/'.$requirementType->id.$suffix;
    }

    private function checklistUrl(Student $student): string
    {
        return self::STUDENTS_URL.'/'.$student->id.'/requirements';
    }

    /**
     * Enrols the student in a section of the fixture school year, which this call makes the active year.
     */
    private function enrollInGrade(Student $student, string $gradeName, string $status = Enrollment::STATUS_ENROLLED): Enrollment
    {
        $this->schoolYear->forceFill(['is_active' => true])->save();
        $gradeLevel = GradeLevel::where('name', $gradeName)->firstOrFail();
        $sectionFactory = $gradeLevel->stage === GradeLevel::STAGE_JHS ? Section::factory()->jhs() : Section::factory();
        $section = $sectionFactory->create(['school_year_id' => $this->schoolYear->id, 'grade_level_id' => $gradeLevel->id]);

        return Enrollment::factory()->create(['student_id' => $student->id, 'section_id' => $section->id, 'status' => $status]);
    }

    private function countQueriesWithoutTokens(): int
    {
        // Sanctum writes the token's last_used_at only on the first request, so token queries are left out of the comparison
        return collect(DB::getQueryLog())->reject(fn (array $loggedQuery) => str_contains($loggedQuery['query'], 'personal_access_tokens'))->count();
    }
}
