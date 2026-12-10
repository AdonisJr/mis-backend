<?php

namespace App\Support;

use App\Models\AttendanceScan;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Today's attendance cards: roster summary, scans per school hour and the latest scans, scoped to the viewer. */
class AttendanceDashboardBuilder
{
    public const SCOPE_ALL = 'all';

    public const SCOPE_OWN_CLASSES = 'own_classes';

    public const FIRST_SCHOOL_HOUR = 6;

    public const LAST_SCHOOL_HOUR = 18;

    public const LATEST_SCAN_LIMIT = 10;

    private const DAY_START_TIME = ' 00:00:00';

    private const DAY_END_TIME = ' 23:59:59';

    private ?bool $isSchoolWideCache = null;

    public function __construct(private readonly User $viewer, private readonly string $today) {}

    /** @return array<string, mixed> */
    public function build(): array
    {
        return [
            'date' => $this->today,
            'scope' => $this->isSchoolWide() ? self::SCOPE_ALL : self::SCOPE_OWN_CLASSES,
            'summary' => $this->buildSummary(new TodayAttendanceRoster($this->buildRosterFilters())),
            'scans_per_hour' => $this->buildHourBuckets($this->buildTodayScanQuery()->pluck('scanned_at')),
            'latest_scans' => $this->buildLatestScans(),
        ];
    }

    private function isSchoolWide(): bool
    {
        return $this->isSchoolWideCache ??= (new ClassListAccess($this->viewer))->isRegistryCaller();
    }

    /** @return array<string, mixed> */
    private function buildRosterFilters(): array
    {
        $rosterFilters = ['date' => $this->today];

        if (! $this->isSchoolWide()) {
            $rosterFilters['section_ids'] = $this->listTeacherSectionIds();
        }

        return $rosterFilters;
    }

    /** @return list<int> */
    private function listTeacherSectionIds(): array
    {
        return SchoolClass::where('teacher_id', $this->viewer->id)->pluck('section_id')
            ->merge(Section::where('adviser_id', $this->viewer->id)->pluck('id'))
            ->unique()
            ->values()
            ->all();
    }

    /** @return array{enrolled: int, present: int, late: int, not_yet_scanned: int} */
    private function buildSummary(TodayAttendanceRoster $roster): array
    {
        $rosterCounts = $roster->countSummary();

        return [
            'enrolled' => $rosterCounts['enrolled'],
            'present' => $rosterCounts['present'] + $rosterCounts['late'],
            'late' => $rosterCounts['late'],
            'not_yet_scanned' => $rosterCounts['absent'],
        ];
    }

    /** @return Builder<AttendanceScan> */
    private function buildTodayScanQuery(): Builder
    {
        $scanQuery = AttendanceScan::query()->whereBetween('scanned_at', [$this->today.self::DAY_START_TIME, $this->today.self::DAY_END_TIME]);

        if ($this->isSchoolWide()) {
            return $scanQuery;
        }

        $scopedStudentIds = TodayAttendanceRoster::applyActivePeriod(Enrollment::query())
            ->whereIn('enrollments.section_id', $this->listTeacherSectionIds())
            ->select('enrollments.student_id');

        return $scanQuery->whereIn('attendance_scans.student_id', $scopedStudentIds);
    }

    /**
     * @param  Collection<int, CarbonInterface>  $scannedTimes
     * @return list<array{hour: int, scan_count: int}>
     */
    private function buildHourBuckets(Collection $scannedTimes): array
    {
        $scanCounts = array_fill_keys(range(self::FIRST_SCHOOL_HOUR, self::LAST_SCHOOL_HOUR), 0);

        foreach ($scannedTimes as $scannedAt) {
            if (isset($scanCounts[$scannedAt->hour])) {
                $scanCounts[$scannedAt->hour]++;
            }
        }

        return array_map(fn (int $hour, int $scanCount) => ['hour' => $hour, 'scan_count' => $scanCount], array_keys($scanCounts), $scanCounts);
    }

    /** @return list<array<string, mixed>> */
    private function buildLatestScans(): array
    {
        return $this->buildTodayScanQuery()
            ->with('student.currentEnrollments.section.gradeLevel')
            ->orderByDesc('scanned_at')
            ->orderByDesc('id')
            ->limit(self::LATEST_SCAN_LIMIT)
            ->get()
            ->map(fn (AttendanceScan $scan) => $this->buildScanRow($scan))
            ->all();
    }

    /** @return array<string, mixed> */
    private function buildScanRow(AttendanceScan $scan): array
    {
        $enrollment = $scan->student->currentEnrollments->sortByDesc('id')->first();

        return [
            'id' => $scan->id,
            'scanned_at' => $scan->scanned_at->toJSON(),
            'direction' => $scan->direction,
            'student' => $scan->student->only(['id', 'lrn', 'first_name', 'middle_name', 'last_name']),
            'grade_level' => $enrollment?->section->gradeLevel->only(['id', 'name']),
            'section' => $enrollment?->section->only(['id', 'name']),
        ];
    }
}
