<?php

namespace App\Support;

use App\Models\Assessment;
use App\Models\Enrollment;
use App\Models\PromissoryNote;
use App\Models\SchoolYear;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Enrollment cards: current head count by grade level and program, the recent intake window and the students on hold. */
class EnrollmentDashboardBuilder
{
    // a 7-day window that includes today
    public const RECENT_DAYS = 7;

    // a positive balance is on hold unless a promissory note is still active
    public const HOLD_NOTE_STATUSES = [PromissoryNote::STATUS_NONE, PromissoryNote::STATUS_BROKEN, PromissoryNote::STATUS_SETTLED, PromissoryNote::STATUS_CANCELLED];

    public function __construct(private readonly string $today) {}

    /** @return array<string, mixed> */
    public function build(): array
    {
        $activeYear = SchoolYear::where('is_active', true)->first(['id', 'name']);
        $gradeSeries = $this->buildGradeSeries();

        return [
            'school_year' => $activeYear?->only(['id', 'name']),
            'enrolled_count' => (int) $gradeSeries->sum('enrolled_count'),
            'by_grade_level' => $gradeSeries->map(fn (object $group) => $this->buildSeriesRow($group))->values()->all(),
            'recent_enrollment_count' => $this->countRecentEnrollments($activeYear),
            'students_on_hold' => $this->countStudentsOnHold(),
        ];
    }

    /** @return Collection<int, object> */
    private function buildGradeSeries(): Collection
    {
        return TodayAttendanceRoster::applyActivePeriod(Enrollment::query())
            ->join('sections', 'sections.id', '=', 'enrollments.section_id')
            ->join('grade_levels', 'grade_levels.id', '=', 'sections.grade_level_id')
            ->leftJoin('programs', 'programs.id', '=', 'sections.program_id')
            ->toBase()
            ->select([
                'grade_levels.id AS grade_level_id',
                'grade_levels.name AS grade_level_name',
                'grade_levels.stage AS grade_level_stage',
                'grade_levels.sort_order AS grade_level_sort_order',
                'programs.id AS program_id',
                'programs.code AS program_code',
                'programs.name AS program_name',
            ])
            ->selectRaw('COUNT(*) AS enrolled_count')
            ->groupBy('grade_levels.id', 'grade_levels.name', 'grade_levels.stage', 'grade_levels.sort_order', 'programs.id', 'programs.code', 'programs.name')
            ->get()
            ->sortBy([['grade_level_sort_order', 'asc'], fn (object $first, object $second) => ($first->program_code ?? '') <=> ($second->program_code ?? '')])
            ->values();
    }

    /** @return array<string, mixed> */
    private function buildSeriesRow(object $group): array
    {
        return [
            'grade_level' => ['id' => $group->grade_level_id, 'name' => $group->grade_level_name, 'stage' => $group->grade_level_stage],
            'program' => $group->program_id === null ? null : ['id' => $group->program_id, 'code' => $group->program_code, 'name' => $group->program_name],
            'enrolled_count' => (int) $group->enrolled_count,
        ];
    }

    private function countRecentEnrollments(?SchoolYear $activeYear): int
    {
        if ($activeYear === null) {
            return 0;
        }

        $windowStart = CarbonImmutable::parse($this->today)->subDays(self::RECENT_DAYS - 1)->toDateString();

        return Enrollment::query()
            ->whereHas('section', fn (Builder $sectionQuery) => $sectionQuery->where('sections.school_year_id', $activeYear->id))
            ->whereDate('enrollments.enrolled_at', '>=', $windowStart)
            ->whereDate('enrollments.enrolled_at', '<=', $this->today)
            ->distinct()
            ->count('enrollments.student_id');
    }

    private function countStudentsOnHold(): int
    {
        $currentAssessments = Assessment::current()->with(['student', 'schoolYear', 'payments'])->get();
        $notes = PromissoryNote::query()->with(['student', 'schoolYear'])->orderByDesc('promissory_notes.id')->get();

        return (new PaymentHoldList($currentAssessments, $notes))->buildRows()
            ->filter(fn (array $row) => $row['balance']->isPositive() && in_array($row['note_status'], self::HOLD_NOTE_STATUSES, true))
            ->unique(fn (array $row) => $row['student']->id)
            ->count();
    }
}
