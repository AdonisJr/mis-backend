<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // literal values: this migration must insert and remove the same rows even if the WorkSchedule constants change later
    private const SEED_ROW = ['name' => 'Regular', 'break_minutes' => 60, 'grace_minutes' => 15, 'is_active' => true, 'is_default' => true];

    private const SEED_WEEKDAYS = [1, 2, 3, 4, 5];

    private const SEED_START_TIME = '07:30:00';

    private const SEED_END_TIME = '16:30:00';

    // the earliest generatable year, so backfilled staff with no hire date are never missing from a schedule
    private const FALLBACK_EFFECTIVE_FROM = '2000-01-01';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $defaultScheduleId = $this->findOrInsertDefaultScheduleId();
        $this->assignUnassignedEmployees($defaultScheduleId);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $defaultScheduleId = DB::table('work_schedules')->where('is_default', true)->value('id');

        if ($defaultScheduleId === null || $this->hasDailyRecords()) {
            return;
        }

        DB::table('employee_work_schedules')->where('work_schedule_id', $defaultScheduleId)->delete();
        DB::table('work_schedule_days')->where('work_schedule_id', $defaultScheduleId)->delete();
        DB::table('work_schedules')->where('id', $defaultScheduleId)->delete();
    }

    // a full rollback drops the records table first, so a missing table means there are no records
    private function hasDailyRecords(): bool
    {
        return Schema::hasTable('employee_daily_records') && DB::table('employee_daily_records')->exists();
    }

    private function findOrInsertDefaultScheduleId(): int
    {
        $existingId = DB::table('work_schedules')->where('is_default', true)->value('id');

        if ($existingId !== null) {
            return (int) $existingId;
        }

        $insertedAt = now();
        $scheduleId = (int) DB::table('work_schedules')->insertGetId([...self::SEED_ROW, 'created_at' => $insertedAt, 'updated_at' => $insertedAt]);

        $dayRows = array_map(fn (int $weekday) => [
            'work_schedule_id' => $scheduleId,
            'weekday' => $weekday,
            'start_time' => self::SEED_START_TIME,
            'end_time' => self::SEED_END_TIME,
            'created_at' => $insertedAt,
            'updated_at' => $insertedAt,
        ], self::SEED_WEEKDAYS);
        DB::table('work_schedule_days')->insert($dayRows);

        return $scheduleId;
    }

    private function assignUnassignedEmployees(int $scheduleId): void
    {
        $assignedEmployeeIds = DB::table('employee_work_schedules')->distinct()->pluck('employee_id')->all();
        $unassignedEmployees = DB::table('employees')->whereNotIn('id', $assignedEmployeeIds)->get(['id', 'hire_date']);
        $insertedAt = now();

        $assignmentRows = $unassignedEmployees->map(fn (object $employee) => [
            'employee_id' => $employee->id,
            'work_schedule_id' => $scheduleId,
            'effective_from' => $employee->hire_date === null ? self::FALLBACK_EFFECTIVE_FROM : Carbon::parse($employee->hire_date)->toDateString(),
            'created_at' => $insertedAt,
            'updated_at' => $insertedAt,
        ])->all();

        foreach (array_chunk($assignmentRows, 500) as $assignmentChunk) {
            DB::table('employee_work_schedules')->insert($assignmentChunk);
        }
    }
};
