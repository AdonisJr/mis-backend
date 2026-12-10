<?php

namespace Tests\Feature;

use App\Models\AttendanceScan;
use App\Models\ClassMeeting;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\SchoolYear;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithAttendance;
use Tests\Feature\Concerns\InteractsWithDashboard;
use Tests\TestCase;

class DashboardAttendanceTest extends TestCase
{
    use InteractsWithAttendance;
    use InteractsWithDashboard;
    use RefreshDatabase;

    private const SATURDAY = '2030-09-07';

    private SchoolYear $schoolYear;

    private Section $section;

    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelToManila(self::MONDAY.' 10:00:00');
        $this->schoolYear = $this->createActiveSchoolYear();
        $this->section = $this->createJhsSection($this->schoolYear);
        $this->adminToken = $this->createDashboardRoleToken(Role::ADMIN);
    }

    /** @return array<string, array{string, int}> */
    public static function provideScanEdges(): array
    {
        return [
            'start of today' => ['2030-09-02 00:00:00', 1],
            'end of today' => ['2030-09-02 23:59:59', 1],
            'end of yesterday' => ['2030-09-01 23:59:59', 0],
            'start of tomorrow' => ['2030-09-03 00:00:00', 0],
        ];
    }

    /** @return array<string, mixed> */
    private function fetchAttendance(?string $token = null): array
    {
        return $this->fetchDashboard($token ?? $this->adminToken, 'attendance')->assertOk()->json('attendance');
    }

    private function createScan(Student $student, string $scannedAt, string $direction = AttendanceScan::DIRECTION_IN): AttendanceScan
    {
        $attendance = StudentAttendance::where('student_id', $student->id)->first()
            ?? $this->createAttendance($student, $this->schoolYear, self::MONDAY);

        return AttendanceScan::factory()->create(['student_attendance_id' => $attendance->id, 'scanned_at' => $scannedAt, 'direction' => $direction]);
    }

    private function createTeacherOf(Section $section): User
    {
        $teacher = User::factory()->teacher()->create();
        SchoolClass::factory()->create(['section_id' => $section->id, 'teacher_id' => $teacher->id]);

        return $teacher;
    }

    private function createTokenOf(User $user): string
    {
        return $user->createToken(self::TOKEN_NAME)->plainTextToken;
    }

    public function test_summary_counts_scanned_late_and_not_yet_scanned(): void
    {
        $present = $this->enrollStudent($this->section);
        $late = $this->enrollStudent($this->section);
        $this->enrollStudent($this->section);
        $this->createAttendance($present, $this->schoolYear, self::MONDAY);
        $this->createAttendance($late, $this->schoolYear, self::MONDAY, ['time_in' => '07:45:00', 'status' => StudentAttendance::STATUS_LATE]);

        $attendance = $this->fetchAttendance();

        $this->assertSame(self::DASHBOARD_ATTENDANCE_KEYS, array_keys($attendance));
        $this->assertSame(self::DASHBOARD_SUMMARY_KEYS, array_keys($attendance['summary']));
        $this->assertSame(['enrolled' => 3, 'present' => 2, 'late' => 1, 'not_yet_scanned' => 1], $attendance['summary']);
        $this->assertSame('all', $attendance['scope']);
        $this->assertSame(self::MONDAY, $attendance['date']);
    }

    public function test_summary_matches_the_attendance_today_summary(): void
    {
        $present = $this->enrollStudent($this->section);
        $this->enrollStudent($this->section);
        $this->createAttendance($present, $this->schoolYear, self::MONDAY);

        $summary = $this->fetchAttendance()['summary'];
        $todaySummary = $this->withToken($this->adminToken)->getJson(self::TODAY_URL)->assertOk()->json('summary');

        $this->assertSame($todaySummary['enrolled'], $summary['enrolled']);
        $this->assertSame($todaySummary['present'] + $todaySummary['late'], $summary['present']);
        $this->assertSame($todaySummary['absent'], $summary['not_yet_scanned']);
    }

    public function test_weekend_has_no_not_yet_scanned(): void
    {
        $this->enrollStudent($this->section);
        $this->travelToManila(self::SATURDAY.' 10:00:00');

        $this->assertSame(['enrolled' => 1, 'present' => 0, 'late' => 0, 'not_yet_scanned' => 0], $this->fetchAttendance()['summary']);
    }

    public function test_scans_per_hour_fills_school_hours_and_ignores_outside_hours(): void
    {
        $student = $this->enrollStudent($this->section);
        $this->createScan($student, '2030-09-02 05:40:00');
        $this->createScan($student, '2030-09-02 07:10:00');
        $this->createScan($student, '2030-09-02 07:50:00', AttendanceScan::DIRECTION_OUT);
        $this->createScan($student, '2030-09-02 19:05:00');

        $hourRows = $this->fetchAttendance()['scans_per_hour'];

        $this->assertCount(13, $hourRows);
        $this->assertSame(range(6, 18), array_column($hourRows, 'hour'));
        $this->assertSame(['hour' => 7, 'scan_count' => 2], $hourRows[1]);
        $this->assertSame(2, array_sum(array_column($hourRows, 'scan_count')));
    }

    #[DataProvider('provideScanEdges')]
    public function test_scan_day_edges(string $scannedAt, int $expectedCount): void
    {
        $student = $this->enrollStudent($this->section);
        $this->createScan($student, $scannedAt);

        $this->assertCount($expectedCount, $this->fetchAttendance()['latest_scans']);
    }

    public function test_latest_scans_lists_ten_newest_with_keys(): void
    {
        $student = $this->enrollStudent($this->section, ['first_name' => 'Zed', 'last_name' => 'Zulu']);

        foreach (range(0, 9) as $minute) {
            $this->createScan($student, '2030-09-02 08:'.sprintf('%02d', $minute).':00');
        }

        $firstTie = $this->createScan($student, '2030-09-02 09:00:00');
        $secondTie = $this->createScan($student, '2030-09-02 09:00:00');
        $latestScans = $this->fetchAttendance()['latest_scans'];

        $this->assertCount(10, $latestScans);
        $this->assertSame([$secondTie->id, $firstTie->id], array_slice(array_column($latestScans, 'id'), 0, 2));
        $this->assertSame(self::DASHBOARD_SCAN_KEYS, array_keys($latestScans[0]));
        $this->assertSame(self::ROW_STUDENT_KEYS, array_keys($latestScans[0]['student']));
        $this->assertSame(CarbonImmutable::parse('2030-09-02 09:00:00', self::MANILA)->toJSON(), $latestScans[0]['scanned_at']);
        $this->assertSame('in', $latestScans[0]['direction']);
        $this->assertSame($this->section->id, $latestScans[0]['section']['id']);
        $this->assertSame($this->section->gradeLevel->id, $latestScans[0]['grade_level']['id']);
    }

    public function test_teacher_sees_only_students_of_classes_they_teach(): void
    {
        $otherSection = $this->createJhsSection($this->schoolYear, 'Bonifacio', 1);
        $own = $this->enrollStudent($this->section);
        $other = $this->enrollStudent($otherSection);
        $this->createScan($own, '2030-09-02 07:00:00');
        $this->createScan($other, '2030-09-02 07:05:00');

        $attendance = $this->fetchAttendance($this->createTokenOf($this->createTeacherOf($this->section)));

        $this->assertSame('own_classes', $attendance['scope']);
        $this->assertSame(1, $attendance['summary']['enrolled']);
        $this->assertSame([$own->id], array_column(array_column($attendance['latest_scans'], 'student'), 'id'));
        $this->assertSame(1, array_sum(array_column($attendance['scans_per_hour'], 'scan_count')));
    }

    public function test_adviser_sees_students_of_the_advisory_section(): void
    {
        $adviser = User::factory()->teacher()->create();
        $this->section->forceFill(['adviser_id' => $adviser->id])->save();
        $student = $this->enrollStudent($this->section);
        $this->createScan($student, '2030-09-02 07:00:00');

        $attendance = $this->fetchAttendance($this->createTokenOf($adviser));

        $this->assertSame(1, $attendance['summary']['enrolled']);
        $this->assertCount(1, $attendance['latest_scans']);
    }

    public function test_teacher_without_classes_sees_zeros(): void
    {
        $this->createScan($this->enrollStudent($this->section), '2030-09-02 07:00:00');

        $attendance = $this->fetchAttendance($this->createTokenOf(User::factory()->teacher()->create()));

        $this->assertSame('own_classes', $attendance['scope']);
        $this->assertSame(['enrolled' => 0, 'present' => 0, 'late' => 0, 'not_yet_scanned' => 0], $attendance['summary']);
        $this->assertSame([], $attendance['latest_scans']);
        $this->assertSame(0, array_sum(array_column($attendance['scans_per_hour'], 'scan_count')));
    }

    public function test_meeting_override_teacher_is_not_scoped_in(): void
    {
        $classTeacher = $this->createTeacherOf($this->section);
        $overrideTeacher = User::factory()->teacher()->create();
        $schoolClass = SchoolClass::where('teacher_id', $classTeacher->id)->firstOrFail();
        ClassMeeting::factory()->create(['class_id' => $schoolClass->id, 'teacher_id' => $overrideTeacher->id]);
        $this->enrollStudent($this->section);

        $attendance = $this->fetchAttendance($this->createTokenOf($overrideTeacher));

        $this->assertSame(0, $attendance['summary']['enrolled']);
    }

    public function test_admin_teacher_sees_every_student(): void
    {
        $this->enrollStudent($this->section);
        $this->enrollStudent($this->createJhsSection($this->schoolYear, 'Bonifacio', 1));

        $attendance = $this->fetchAttendance($this->createDashboardRoleToken(Role::ADMIN, Role::TEACHER));

        $this->assertSame('all', $attendance['scope']);
        $this->assertSame(2, $attendance['summary']['enrolled']);
    }

    public function test_query_count_is_independent_of_rows(): void
    {
        $this->createScan($this->enrollStudent($this->section), '2030-09-02 07:00:00');

        DB::enableQueryLog();
        $this->assertCount(1, $this->fetchAttendance()['latest_scans']);
        $singleRowCount = $this->countDashboardQueries();

        foreach (range(1, 3) as $rowNumber) {
            $this->createScan($this->enrollStudent($this->section), '2030-09-02 07:0'.$rowNumber.':00');
        }

        DB::flushQueryLog();
        $this->assertCount(4, $this->fetchAttendance()['latest_scans']);

        $this->assertSame($singleRowCount, $this->countDashboardQueries());
    }

    public function test_no_active_school_year_returns_zeros(): void
    {
        $this->schoolYear->forceFill(['is_active' => false])->save();

        $attendance = $this->fetchAttendance();

        $this->assertSame(['enrolled' => 0, 'present' => 0, 'late' => 0, 'not_yet_scanned' => 0], $attendance['summary']);
        $this->assertCount(13, $attendance['scans_per_hour']);
        $this->assertSame(0, array_sum(array_column($attendance['scans_per_hour'], 'scan_count')));
        $this->assertSame([], $attendance['latest_scans']);
    }
}
