<?php

namespace Tests\Feature;

use App\Models\AttendanceScan;
use App\Models\Role;
use App\Models\StudentAttendance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithAttendance;
use Tests\TestCase;

class AttendanceScanDetailTest extends TestCase
{
    use InteractsWithAttendance;
    use RefreshDatabase;

    private const SCAN_KEYS = ['id', 'date', 'scanned_at', 'direction'];

    private const DAY = '2030-09-02';

    /**
     * @return array<string, array{string}>
     */
    public static function provideReadRoles(): array
    {
        return [
            'admin' => [Role::ADMIN],
            'registrar' => [Role::REGISTRAR],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideBlockedRoles(): array
    {
        return [
            'cashier' => [Role::CASHIER],
            'teacher' => [Role::TEACHER],
            'accountant' => [Role::ACCOUNTANT],
            'student' => [Role::STUDENT],
            'parent' => [Role::PARENT],
        ];
    }

    private function buildScansUrl(int|string $attendanceId): string
    {
        return self::RECORDS_URL.'/'.$attendanceId.'/scans';
    }

    #[DataProvider('provideReadRoles')]
    public function test_staff_reads_the_day_oldest_first(string $roleName): void
    {
        $attendance = StudentAttendance::factory()->create(['date' => self::DAY]);
        AttendanceScan::factory()->out()->create(['student_attendance_id' => $attendance->id, 'scanned_at' => self::DAY.' 16:00:00']);
        AttendanceScan::factory()->create(['student_attendance_id' => $attendance->id, 'scanned_at' => self::DAY.' 07:00:00']);
        AttendanceScan::factory()->create(['student_attendance_id' => $attendance->id, 'scanned_at' => self::DAY.' 13:00:00']);

        $scansResponse = $this->withToken($this->createRoleToken($roleName))->getJson($this->buildScansUrl($attendance->id))->assertOk();

        $this->assertSame(['scans'], array_keys($scansResponse->json()));
        $this->assertSame(self::SCAN_KEYS, array_keys($scansResponse->json('scans.0')));
        $this->assertSame('2030-09-01T23:00:00.000000Z', $scansResponse->json('scans.0.scanned_at'));
        $this->assertSame([AttendanceScan::DIRECTION_IN, AttendanceScan::DIRECTION_IN, AttendanceScan::DIRECTION_OUT], array_column($scansResponse->json('scans'), 'direction'));
        $this->assertSame(self::DAY, $scansResponse->json('scans.0.date'));
    }

    public function test_a_day_logged_before_the_scan_log_returns_an_empty_list(): void
    {
        $attendance = StudentAttendance::factory()->create(['date' => self::DAY]);

        $this->withToken($this->createRoleToken(Role::ADMIN))->getJson($this->buildScansUrl($attendance->id))->assertOk()->assertExactJson(['scans' => []]);
    }

    public function test_an_unknown_id_returns_404(): void
    {
        $this->withToken($this->createRoleToken(Role::ADMIN))->getJson($this->buildScansUrl(999999))->assertNotFound();
    }

    public function test_guests_get_401(): void
    {
        $this->getJson($this->buildScansUrl(1))->assertUnauthorized()->assertExactJson(self::UNAUTHENTICATED_BODY);
    }

    #[DataProvider('provideBlockedRoles')]
    public function test_other_roles_get_403(string $roleName): void
    {
        $attendance = StudentAttendance::factory()->create(['date' => self::DAY]);

        $this->withToken($this->createRoleToken($roleName))->getJson($this->buildScansUrl($attendance->id))->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
    }
}
