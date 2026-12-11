<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // literal values: this migration must insert and remove the same rows even if the PaySchedule constants change later
    private const SEED_ROW = ['name' => 'Semi-monthly', 'frequency' => 'semi_monthly', 'first_cutoff_end_day' => 15, 'pay_weekday' => null, 'is_active' => true, 'is_default' => true];

    // the earliest generatable year, so backfilled staff with no hire date are never missing from a period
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
        $defaultScheduleId = DB::table('pay_schedules')->where('is_default', true)->value('id');

        if ($defaultScheduleId === null || DB::table('pay_periods')->where('pay_schedule_id', $defaultScheduleId)->exists()) {
            return;
        }

        DB::table('employee_pay_schedules')->where('pay_schedule_id', $defaultScheduleId)->delete();
        DB::table('pay_schedules')->where('id', $defaultScheduleId)->delete();
    }

    private function findOrInsertDefaultScheduleId(): int
    {
        $existingId = DB::table('pay_schedules')->where('is_default', true)->value('id');

        if ($existingId !== null) {
            return (int) $existingId;
        }

        $insertedAt = now();

        return (int) DB::table('pay_schedules')->insertGetId([...self::SEED_ROW, 'created_at' => $insertedAt, 'updated_at' => $insertedAt]);
    }

    private function assignUnassignedEmployees(int $scheduleId): void
    {
        $assignedEmployeeIds = DB::table('employee_pay_schedules')->distinct()->pluck('employee_id')->all();
        $unassignedEmployees = DB::table('employees')->whereNotIn('id', $assignedEmployeeIds)->get(['id', 'hire_date']);
        $insertedAt = now();

        $assignmentRows = $unassignedEmployees->map(fn (object $employee) => [
            'employee_id' => $employee->id,
            'pay_schedule_id' => $scheduleId,
            'effective_from' => $employee->hire_date === null ? self::FALLBACK_EFFECTIVE_FROM : Carbon::parse($employee->hire_date)->toDateString(),
            'created_at' => $insertedAt,
            'updated_at' => $insertedAt,
        ])->all();

        foreach (array_chunk($assignmentRows, 500) as $assignmentChunk) {
            DB::table('employee_pay_schedules')->insert($assignmentChunk);
        }
    }
};
