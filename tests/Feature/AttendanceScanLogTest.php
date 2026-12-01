<?php

namespace Tests\Feature;

use App\Models\AttendanceScan;
use App\Models\SchoolYear;
use App\Models\Student;
use App\Models\StudentAttendance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithAttendance;
use Tests\TestCase;

class AttendanceScanLogTest extends TestCase
{
    use InteractsWithAttendance;
    use RefreshDatabase;

    private const SCAN_INDEX = 'attendance_scans_attendance_scanned_index';

    private SchoolYear $schoolYear;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->schoolYear = $this->createActiveSchoolYear();
        $this->student = $this->enrollStudent($this->createJhsSection($this->schoolYear), ['rfid' => self::UID, 'last_name' => self::ABAD]);
    }

    /**
     * @return array<string, array{string|null, string, string|null}>
     */
    public static function provideLegacyRows(): array
    {
        return [
            'no time out continues with out' => [null, AttendanceScan::DIRECTION_OUT, '12:00:00'],
            'time out set continues with in' => ['11:00:00', AttendanceScan::DIRECTION_IN, '11:00:00'],
        ];
    }

    private function tapAt(string $time): void
    {
        $this->travelToManila(self::MONDAY.' '.$time);
        $this->postScan(['rfid' => self::UID])->assertOk();
    }

    /**
     * @return list<string>
     */
    private function listDirections(): array
    {
        return AttendanceScan::orderBy('scanned_at')->orderBy('id')->pluck('direction')->all();
    }

    public function test_first_tap_logs_an_in_scan_linked_to_the_summary_row(): void
    {
        $this->tapAt('07:00:00');

        $attendance = StudentAttendance::firstOrFail();
        $scan = AttendanceScan::firstOrFail();

        $this->assertSame(1, AttendanceScan::count());
        $this->assertSame(
            [$attendance->id, $this->student->id, $this->schoolYear->id, self::MONDAY, self::MONDAY.' 07:00:00', AttendanceScan::DIRECTION_IN],
            [$scan->student_attendance_id, $scan->student_id, $scan->school_year_id, $scan->date->toDateString(), $scan->scanned_at->format('Y-m-d H:i:s'), $scan->direction],
        );
    }

    public function test_taps_alternate_in_and_out(): void
    {
        foreach (['07:00:00', '12:00:00', '13:00:00', '16:00:00'] as $time) {
            $this->tapAt($time);
        }

        $this->assertSame(
            [AttendanceScan::DIRECTION_IN, AttendanceScan::DIRECTION_OUT, AttendanceScan::DIRECTION_IN, AttendanceScan::DIRECTION_OUT],
            $this->listDirections(),
        );
    }

    public function test_summary_keeps_the_first_in_and_the_last_out(): void
    {
        $this->tapAt('07:00:00');
        $this->tapAt('12:00:00');
        $this->tapAt('13:00:00');

        $this->assertSame('12:00:00', StudentAttendance::firstOrFail()->time_out);

        $this->tapAt('16:00:00');

        $attendance = StudentAttendance::firstOrFail();
        $this->assertSame('07:00:00', $attendance->time_in);
        $this->assertSame('16:00:00', $attendance->time_out);
        $this->assertSame(1, StudentAttendance::count());
    }

    public function test_a_later_in_never_changes_the_time_in_or_the_status(): void
    {
        $this->tapAt('07:45:00');
        $this->tapAt('12:00:00');
        $this->tapAt('13:00:00');

        $attendance = StudentAttendance::firstOrFail();
        $this->assertSame('07:45:00', $attendance->time_in);
        $this->assertSame(StudentAttendance::STATUS_LATE, $attendance->status);
    }

    public function test_a_new_manila_day_restarts_at_in(): void
    {
        $this->tapAt('07:00:00');
        $this->tapAt('16:00:00');
        $this->travelToManila('2030-09-03 07:00:00');
        $this->postScan(['rfid' => self::UID])->assertOk();

        $this->assertSame(2, StudentAttendance::count());
        $this->assertSame(AttendanceScan::DIRECTION_IN, AttendanceScan::orderByDesc('id')->value('direction'));
        $this->assertSame(3, AttendanceScan::count());
    }

    public function test_tap_inside_the_debounce_window_is_not_logged_and_the_edge_is(): void
    {
        $this->tapAt('07:00:00');
        $this->tapAt('07:00:59');

        $this->assertSame(1, AttendanceScan::count());
        $this->assertNull(StudentAttendance::firstOrFail()->time_out);

        $this->tapAt('07:01:00');

        $this->assertSame([AttendanceScan::DIRECTION_IN, AttendanceScan::DIRECTION_OUT], $this->listDirections());
    }

    public function test_debounce_is_measured_from_the_latest_scan(): void
    {
        $this->tapAt('07:00:00');
        $this->tapAt('12:00:00');
        $this->tapAt('13:00:00');
        $this->tapAt('13:00:30');

        $this->assertSame(3, AttendanceScan::count());
        $this->assertSame('12:00:00', StudentAttendance::firstOrFail()->time_out);
    }

    #[DataProvider('provideLegacyRows')]
    public function test_a_day_logged_before_the_scan_log_continues_from_its_summary_row(?string $timeOut, string $expectedDirection, string $expectedTimeOut): void
    {
        $this->createAttendance($this->student, $this->schoolYear, self::MONDAY, ['time_in' => '07:00:00', 'time_out' => $timeOut]);

        $this->tapAt('12:00:00');

        $this->assertSame([$expectedDirection], $this->listDirections());
        $this->assertSame($expectedTimeOut, StudentAttendance::firstOrFail()->time_out);
    }

    public function test_a_legacy_row_debounces_from_its_summary_time(): void
    {
        $this->createAttendance($this->student, $this->schoolYear, self::MONDAY, ['time_in' => '07:00:00']);

        $this->tapAt('07:00:30');

        $this->assertSame(0, AttendanceScan::count());
        $this->assertNull(StudentAttendance::firstOrFail()->time_out);
    }

    public function test_scans_are_indexed_by_summary_row_and_time(): void
    {
        $scanIndex = collect(Schema::getIndexes('attendance_scans'))->firstWhere('name', self::SCAN_INDEX);

        $this->assertNotNull($scanIndex);
        $this->assertSame(['student_attendance_id', 'scanned_at'], $scanIndex['columns']);
    }

    public function test_deleting_the_summary_row_deletes_its_scans(): void
    {
        $this->tapAt('07:00:00');
        $this->tapAt('12:00:00');

        StudentAttendance::firstOrFail()->delete();

        $this->assertSame(0, AttendanceScan::count());
    }
}
