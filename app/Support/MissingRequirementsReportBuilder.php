<?php

namespace App\Support;

use App\Models\Enrollment;
use App\Models\RequirementType;
use App\Models\SchoolYear;
use App\Models\Student;
use App\Models\Term;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Lists the students with a pending required requirement. All filters are optional and combine with AND.
 */
class MissingRequirementsReportBuilder
{
    private const FILTER_KEYS = ['school_year_id', 'term_id', 'grade_level_id', 'section_id', 'requirement_type_id'];

    /** @var array<string, int|null>|null */
    private ?array $resolvedFilters = null;

    /**
     * @param  array<string, mixed>  $filters
     */
    public function __construct(private readonly array $filters) {}

    /**
     * @return array<string, int|null>
     */
    public function resolveFilters(): array
    {
        if ($this->resolvedFilters !== null) {
            return $this->resolvedFilters;
        }

        $resolvedFilters = [];

        foreach (self::FILTER_KEYS as $filterKey) {
            $resolvedFilters[$filterKey] = $this->readFilter($filterKey);
        }

        $resolvedFilters['school_year_id'] ??= SchoolYear::where('is_active', true)->value('id');
        // the active term is only a default when it belongs to the period being reported
        $resolvedFilters['term_id'] ??= Term::where('is_active', true)->where('school_year_id', $resolvedFilters['school_year_id'])->value('id');

        return $this->resolvedFilters = $resolvedFilters;
    }

    /**
     * @return Collection<int, Student> students with the relations periodEnrollment and pendingRequirementTypes set
     */
    public function build(): Collection
    {
        $periodEnrollments = $this->keepFilteredEnrollments($this->loadPeriodEnrollments());
        $students = $this->loadStudents($periodEnrollments);
        $finder = new ApplicableRequirementFinder($students);
        $typeFilterId = $this->resolveFilters()['requirement_type_id'];

        return $students
            ->each(fn (Student $student) => $student
                ->setRelation('periodEnrollment', $periodEnrollments->get($student->id))
                ->setRelation('pendingRequirementTypes', $finder->listPendingRequiredTypes($student)))
            ->filter(fn (Student $student) => $this->hasReportablePending($student->pendingRequirementTypes, $typeFilterId))
            ->values();
    }

    private function readFilter(string $filterKey): ?int
    {
        return isset($this->filters[$filterKey]) ? (int) $this->filters[$filterKey] : null;
    }

    /**
     * @param  Collection<int, RequirementType>  $pendingTypes
     */
    private function hasReportablePending(Collection $pendingTypes, ?int $typeFilterId): bool
    {
        if ($typeFilterId === null) {
            return $pendingTypes->isNotEmpty();
        }

        return $pendingTypes->contains('id', $typeFilterId);
    }

    /**
     * @return Collection<int, Enrollment> the highest-id listed enrollment of the period, keyed by student id
     */
    private function loadPeriodEnrollments(): Collection
    {
        $resolvedFilters = $this->resolveFilters();

        return Enrollment::whereIn('status', Enrollment::LISTED_STATUSES)
            ->whereHas('section', fn (Builder $sectionQuery) => $sectionQuery->where('school_year_id', $resolvedFilters['school_year_id']))
            ->when($resolvedFilters['term_id'], fn (Builder $periodQuery, int $termId) => $periodQuery->where(fn (Builder $termQuery) => $termQuery->whereNull('term_id')->orWhere('term_id', $termId)))
            ->with(['section.gradeLevel', 'term.schoolYear'])
            ->orderByDesc('id')
            ->get()
            ->unique('student_id')
            ->keyBy('student_id');
    }

    /**
     * @param  Collection<int, Enrollment>  $periodEnrollments
     * @return Collection<int, Enrollment>
     */
    private function keepFilteredEnrollments(Collection $periodEnrollments): Collection
    {
        $resolvedFilters = $this->resolveFilters();

        return $periodEnrollments
            ->when($resolvedFilters['grade_level_id'], fn (Collection $enrollments, int $gradeLevelId) => $enrollments->filter(fn (Enrollment $enrollment) => $enrollment->section->grade_level_id === $gradeLevelId))
            ->when($resolvedFilters['section_id'], fn (Collection $enrollments, int $sectionId) => $enrollments->filter(fn (Enrollment $enrollment) => $enrollment->section_id === $sectionId));
    }

    /**
     * @param  Collection<int, Enrollment>  $periodEnrollments
     * @return Collection<int, Student>
     */
    private function loadStudents(Collection $periodEnrollments): Collection
    {
        $resolvedFilters = $this->resolveFilters();
        $isEnrollmentFiltered = $resolvedFilters['grade_level_id'] !== null || $resolvedFilters['section_id'] !== null;

        return Student::query()
            ->when($isEnrollmentFiltered, fn (Builder $studentQuery) => $studentQuery->whereIn('id', $periodEnrollments->keys()))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id')
            ->get();
    }
}
