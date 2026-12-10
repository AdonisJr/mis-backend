<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\Program;
use App\Models\Section;
use App\Models\Student;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithDashboard;
use Tests\Feature\Concerns\InteractsWithPaymentHolds;
use Tests\TestCase;

class DashboardEnrollmentTest extends TestCase
{
    use InteractsWithDashboard;
    use InteractsWithPaymentHolds;
    use RefreshDatabase;

    private const TODAY = '2030-09-02';

    private const ATTENDANCE_TODAY_URL = '/api/mis/attendance/today';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpHoldFixtures();
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 10:00:00', self::MANILA));
        $this->schoolYear->forceFill(['is_active' => true])->save();
    }

    /** @return array<string, array{string, int}> */
    public static function provideRecentEdges(): array
    {
        return [
            'six days ago' => ['2030-08-27', 1],
            'today' => ['2030-09-02', 1],
            'seven days ago' => ['2030-08-26', 0],
        ];
    }

    /** @return array<string, mixed> */
    private function fetchEnrollment(): array
    {
        return $this->fetchDashboard($this->adminToken, 'enrollment')->assertOk()->json('enrollment');
    }

    private function createJhsSection(): Section
    {
        return Section::factory()->jhs()->create(['school_year_id' => $this->schoolYear->id]);
    }

    private function createShsSection(string $gradeLevelName, string $programCode): Section
    {
        $program = Program::where('code', $programCode)->first() ?? Program::factory()->shs()->create(['code' => $programCode]);

        return Section::factory()->create([
            'school_year_id' => $this->schoolYear->id,
            'grade_level_id' => $this->findGradeLevelId($gradeLevelName),
            'program_id' => $program->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $enrollmentFields
     */
    private function enrollInto(Section $section, array $enrollmentFields = [], ?Student $student = null): Enrollment
    {
        return Enrollment::factory()->create(['student_id' => ($student ?? Student::factory()->create())->id, 'section_id' => $section->id, ...$enrollmentFields]);
    }

    public function test_enrolled_count_counts_current_enrollments_once(): void
    {
        $section = $this->createJhsSection();
        $this->enrollInto($section);
        $this->enrollInto($section);
        $this->enrollInto($section, ['status' => Enrollment::STATUS_DROPPED, 'ended_at' => '2030-08-01']);
        $this->enrollInto(Section::factory()->jhs()->create());

        $enrollment = $this->fetchEnrollment();

        $this->assertSame(self::DASHBOARD_ENROLLMENT_KEYS, array_keys($enrollment));
        $this->assertSame(['id' => $this->schoolYear->id, 'name' => '2030-2031'], $enrollment['school_year']);
        $this->assertSame(2, $enrollment['enrolled_count']);
    }

    public function test_grade_level_series_splits_shs_strands(): void
    {
        $this->enrollInto($this->createJhsSection());
        $this->enrollInto($this->createJhsSection());
        $this->enrollInto($this->createShsSection(self::GRADE_11, 'STEM'));
        $this->enrollInto($this->createShsSection(self::GRADE_11, 'ABM'));

        $series = $this->fetchEnrollment()['by_grade_level'];

        $this->assertCount(3, $series);
        $this->assertSame(self::DASHBOARD_SERIES_KEYS, array_keys($series[0]));
        $this->assertSame(['id', 'name', 'stage'], array_keys($series[0]['grade_level']));
        $this->assertSame($this->findGradeLevelId(self::GRADE_7), $series[0]['grade_level']['id']);
        $this->assertSame(self::GRADE_7, $series[0]['grade_level']['name']);
        $this->assertNull($series[0]['program']);
        $this->assertSame(2, $series[0]['enrolled_count']);
        $this->assertSame(['ABM', 'STEM'], [$series[1]['program']['code'], $series[2]['program']['code']]);
        $this->assertSame(['id', 'code', 'name'], array_keys($series[1]['program']));
        $this->assertSame(self::GRADE_11, $series[1]['grade_level']['name']);
    }

    #[DataProvider('provideRecentEdges')]
    public function test_recent_enrollment_window_edges(string $enrolledAt, int $expectedCount): void
    {
        $this->enrollInto($this->createJhsSection(), ['enrolled_at' => $enrolledAt]);

        $this->assertSame($expectedCount, $this->fetchEnrollment()['recent_enrollment_count']);
    }

    public function test_recent_enrollments_count_each_student_once(): void
    {
        $student = Student::factory()->create();
        $this->enrollInto($this->createJhsSection(), ['enrolled_at' => '2030-08-30', 'status' => Enrollment::STATUS_MOVED, 'ended_at' => '2030-08-31'], $student);
        $this->enrollInto($this->createJhsSection(), ['enrolled_at' => '2030-09-01'], $student);

        $this->assertSame(1, $this->fetchEnrollment()['recent_enrollment_count']);
    }

    public function test_students_on_hold_follow_the_payment_hold_rule(): void
    {
        $noNote = Student::factory()->create();
        $this->createYearAssessment($this->year2028, '3000.00', $noNote);
        $this->createYearAssessment($this->year2029, '2000.00', $noNote);

        $activeNote = Student::factory()->create();
        $this->createYearAssessment($this->year2028, '3000.00', $activeNote);
        $this->createNote($this->year2028, ['promise_date' => '2030-09-30'], $activeNote);

        $brokenNote = Student::factory()->create();
        $this->createYearAssessment($this->year2028, '3000.00', $brokenNote);
        $this->createNote($this->year2028, ['promise_date' => '2030-08-01'], $brokenNote);

        $paid = Student::factory()->create();
        $this->payAssessment($this->createYearAssessment($this->year2028, '3000.00', $paid), '3000.00');

        $fulfilled = Student::factory()->create();
        $this->payAssessment($this->createYearAssessment($this->year2028, '3000.00', $fulfilled), '3000.00');
        $this->createNote($this->year2028, ['promise_date' => '2030-08-01'], $fulfilled);

        $this->assertSame(2, $this->fetchEnrollment()['students_on_hold']);
    }

    public function test_enrolled_count_matches_the_attendance_roster(): void
    {
        $this->enrollInto($this->createJhsSection());
        $this->enrollInto($this->createShsSection(self::GRADE_11, 'ABM'));

        $rosterEnrolled = $this->withToken($this->adminToken)->getJson(self::ATTENDANCE_TODAY_URL)->assertOk()->json('summary.enrolled');

        $this->assertSame($rosterEnrolled, $this->fetchEnrollment()['enrolled_count']);
        $this->assertSame(2, $rosterEnrolled);
    }

    public function test_no_active_school_year_returns_zeros(): void
    {
        $this->enrollInto($this->createJhsSection(), ['enrolled_at' => self::TODAY]);
        $this->schoolYear->forceFill(['is_active' => false])->save();

        $enrollment = $this->fetchEnrollment();

        $this->assertNull($enrollment['school_year']);
        $this->assertSame(0, $enrollment['enrolled_count']);
        $this->assertSame([], $enrollment['by_grade_level']);
        $this->assertSame(0, $enrollment['recent_enrollment_count']);
    }

    public function test_query_count_is_independent_of_rows(): void
    {
        $section = $this->createJhsSection();
        $this->enrollInto($section);

        DB::enableQueryLog();
        $this->assertSame(1, $this->fetchEnrollment()['enrolled_count']);
        $singleRowCount = $this->countDashboardQueries();

        foreach (range(1, 3) as $rowNumber) {
            $this->enrollInto($section);
        }

        DB::flushQueryLog();
        $this->assertSame(4, $this->fetchEnrollment()['enrolled_count']);

        $this->assertSame($singleRowCount, $this->countDashboardQueries());
    }
}
