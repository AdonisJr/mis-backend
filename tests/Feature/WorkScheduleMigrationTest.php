<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeDailyRecord;
use App\Models\EmployeeWorkSchedule;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleDay;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithTimekeeping;
use Tests\TestCase;

class WorkScheduleMigrationTest extends TestCase
{
    use InteractsWithTimekeeping;
    use RefreshDatabase;

    private Migration $seedMigration;

    protected function setUp(): void
    {
        parent::setUp();

        // a fresh instance, like a real re-run after a rollback
        $this->seedMigration = require glob(database_path('migrations/*_seed_regular_work_schedule.php'))[0];
    }

    public function test_seeded_regular_schedule_has_the_default_values_and_five_days(): void
    {
        $this->assertSame(1, WorkSchedule::count());
        $seededSchedule = WorkSchedule::findDefault();

        $this->assertSame(['Regular', 60, 15, true, true], [$seededSchedule->name, $seededSchedule->break_minutes, $seededSchedule->grace_minutes, $seededSchedule->is_active, $seededSchedule->is_default]);
        $this->assertSame(5, WorkScheduleDay::count());
        $this->assertSame([1, 2, 3, 4, 5], $seededSchedule->days->pluck('weekday')->all());
        $this->assertSame(['07:30:00', '16:30:00'], [$seededSchedule->days->first()->start_time, $seededSchedule->days->first()->end_time]);
    }

    public function test_existing_employees_each_get_one_assignment_from_hire_date_or_the_fallback(): void
    {
        $hiredEmployee = Employee::factory()->create(['hire_date' => '2020-01-15']);
        $undatedEmployee = Employee::factory()->create(['hire_date' => null]);

        $this->seedMigration->up();

        $hiredAssignments = $hiredEmployee->workScheduleAssignments()->get();
        $undatedAssignments = $undatedEmployee->workScheduleAssignments()->get();
        $this->assertCount(1, $hiredAssignments);
        $this->assertCount(1, $undatedAssignments);
        $this->assertSame('2020-01-15', $hiredAssignments->first()->effective_from->toDateString());
        $this->assertSame('2000-01-01', $undatedAssignments->first()->effective_from->toDateString());

        $this->seedMigration->up();

        $this->assertSame(2, EmployeeWorkSchedule::count());
        $this->assertSame(1, WorkSchedule::count());
        $this->assertSame(5, WorkScheduleDay::count());
    }

    public function test_down_removes_the_default_with_no_records_and_keeps_it_once_a_record_exists(): void
    {
        $employee = Employee::factory()->create(['hire_date' => '2020-01-15']);
        $this->seedMigration->up();
        EmployeeDailyRecord::factory()->create(['employee_id' => $employee->id]);

        $this->seedMigration->down();

        $this->assertSame(1, WorkSchedule::count());
        $this->assertSame(1, EmployeeWorkSchedule::count());

        EmployeeDailyRecord::query()->delete();
        $this->seedMigration->down();

        $this->assertSame(0, WorkSchedule::count());
        $this->assertSame(0, WorkScheduleDay::count());
        $this->assertSame(0, EmployeeWorkSchedule::count());
    }
}
