<?php

namespace App\Support;

use App\Models\Enrollment;
use App\Models\GradeLevel;
use App\Models\RequirementType;
use App\Models\Student;
use App\Models\StudentRequirement;
use Illuminate\Support\Collection;

/**
 * Works out, for a batch of students, which requirement types apply and which are still incomplete.
 * Every query runs once in the constructor, whatever the batch size, so a list page costs a fixed number of queries.
 */
class ApplicableRequirementFinder
{
    /** @var Collection<int, RequirementType> */
    private Collection $activeTypes;

    /** @var Collection<int, GradeLevel|null> keyed by student id */
    private Collection $gradeLevelByStudent;

    /** @var Collection<string, StudentRequirement> keyed by "student_id-type_id" */
    private Collection $recordsByKey;

    /**
     * @param  Collection<int, Student>  $students
     */
    public function __construct(Collection $students)
    {
        $this->activeTypes = RequirementType::active()->ordered()->with('gradeLevels:id')->get();
        $this->gradeLevelByStudent = $this->resolveGradeLevels($students);
        $this->recordsByKey = StudentRequirement::whereIn('student_id', $students->pluck('id'))->get()
            ->keyBy(fn (StudentRequirement $record) => $this->buildRecordKey($record->student_id, $record->requirement_type_id));
    }

    public function findGradeLevel(Student $student): ?GradeLevel
    {
        return $this->gradeLevelByStudent->get($student->id);
    }

    /** @return Collection<int, RequirementType> */
    public function listApplicableTypes(Student $student): Collection
    {
        $gradeLevelId = $this->findGradeLevel($student)?->id;

        return $this->activeTypes->filter(fn (RequirementType $type) => $type->isApplicableTo($student->admission_type, $gradeLevelId))->values();
    }

    public function isApplicable(Student $student, RequirementType $requirementType): bool
    {
        return $requirementType->is_active && $requirementType->isApplicableTo($student->admission_type, $this->findGradeLevel($student)?->id);
    }

    public function findRecord(Student $student, RequirementType $requirementType): ?StudentRequirement
    {
        return $this->recordsByKey->get($this->buildRecordKey($student->id, $requirementType->id));
    }

    /** @return Collection<int, RequirementType> */
    public function listPendingRequiredTypes(Student $student): Collection
    {
        return $this->listApplicableTypes($student)
            ->filter(fn (RequirementType $type) => $type->is_required && $this->isPending($this->findRecord($student, $type)))
            ->values();
    }

    public function countIncomplete(Student $student): int
    {
        return $this->listPendingRequiredTypes($student)->count();
    }

    private function isPending(?StudentRequirement $record): bool
    {
        return $record === null || $record->status === StudentRequirement::STATUS_PENDING;
    }

    private function buildRecordKey(int $studentId, int $requirementTypeId): string
    {
        return $studentId.'-'.$requirementTypeId;
    }

    /**
     * @param  Collection<int, Student>  $students
     * @return Collection<int, GradeLevel|null>
     */
    private function resolveGradeLevels(Collection $students): Collection
    {
        $studentIds = $students->pluck('id')->all();
        $loadedLevels = $this->collectLoadedCurrentLevels($students);
        // a list page already eager-loads the current enrollments, so it is not asked for again
        $currentLevelIds = $loadedLevels === null ? $this->queryCurrentLevelIds($studentIds) : collect();
        $fallbackLevelIds = $this->queryFallbackLevelIds($studentIds);
        $queriedLevels = GradeLevel::whereIn('id', $currentLevelIds->merge($fallbackLevelIds)->unique()->values())->get()->keyBy('id');

        return $students->mapWithKeys(function (Student $student) use ($loadedLevels, $currentLevelIds, $fallbackLevelIds, $queriedLevels) {
            $queriedLevelId = $currentLevelIds->get($student->id) ?? $fallbackLevelIds->get($student->id);

            return [$student->id => $loadedLevels?->get($student->id) ?? ($queriedLevelId === null ? null : $queriedLevels->get($queriedLevelId))];
        });
    }

    /**
     * @param  Collection<int, Student>  $students
     * @return Collection<int, GradeLevel>|null null when the batch did not load its current enrollments
     */
    private function collectLoadedCurrentLevels(Collection $students): ?Collection
    {
        $isLoaded = $students->isNotEmpty() && $students->every(fn (Student $student) => $student->relationLoaded('currentEnrollments'));

        if (! $isLoaded) {
            return null;
        }

        return $students
            ->mapWithKeys(fn (Student $student) => [$student->id => $student->currentEnrollments->sortByDesc('id')->first()?->section->gradeLevel])
            ->filter();
    }

    /**
     * @param  list<int>  $studentIds
     * @return Collection<int, int> grade level id keyed by student id
     */
    private function queryCurrentLevelIds(array $studentIds): Collection
    {
        return Enrollment::current()
            ->join('sections', 'sections.id', '=', 'enrollments.section_id')
            ->whereIn('enrollments.student_id', $studentIds)
            ->orderByDesc('enrollments.id')
            ->get(['enrollments.student_id', 'sections.grade_level_id'])
            ->unique('student_id')
            ->pluck('grade_level_id', 'student_id');
    }

    /**
     * @param  list<int>  $studentIds
     * @return Collection<int, int> grade level id keyed by student id
     */
    private function queryFallbackLevelIds(array $studentIds): Collection
    {
        return Enrollment::query()
            ->join('sections', 'sections.id', '=', 'enrollments.section_id')
            ->join('school_years', 'school_years.id', '=', 'sections.school_year_id')
            ->whereIn('enrollments.status', Enrollment::LISTED_STATUSES)
            ->whereIn('enrollments.student_id', $studentIds)
            ->orderByDesc('school_years.start_date')
            ->orderByDesc('enrollments.id')
            ->get(['enrollments.student_id', 'sections.grade_level_id'])
            ->unique('student_id')
            ->pluck('grade_level_id', 'student_id');
    }
}
