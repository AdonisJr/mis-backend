<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeePaySchedule;
use App\Models\PayPeriod;
use App\Models\PaySchedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithPayrollSetup;
use Tests\TestCase;

class PayScheduleMigrationTest extends TestCase
{
    use InteractsWithPayrollSetup;
    use RefreshDatabase;

    private Migration $seedMigration;

    protected function setUp(): void
    {
        parent::setUp();

        // a fresh instance, like a real re-run after a rollback
        $this->seedMigration = require glob(database_path('migrations/*_seed_semi_monthly_pay_schedule.php'))[0];
    }

    public function test_seeded_semi_monthly_schedule_has_the_default_values(): void
    {
        $this->assertSame(1, PaySchedule::count());
        $seededSchedule = $this->findSeededSchedule();

        $this->assertSame('Semi-monthly', $seededSchedule->name);
        $this->assertSame(PaySchedule::FREQUENCY_SEMI_MONTHLY, $seededSchedule->frequency);
        $this->assertSame(15, $seededSchedule->first_cutoff_end_day);
        $this->assertNull($seededSchedule->pay_weekday);
        $this->assertTrue($seededSchedule->is_active);
        $this->assertTrue($seededSchedule->is_default);
    }

    public function test_existing_employees_each_get_one_assignment_from_hire_date_or_today(): void
    {
        $hiredEmployee = Employee::factory()->create(['hire_date' => '2020-01-15']);
        $undatedEmployee = Employee::factory()->create(['hire_date' => null]);

        $this->seedMigration->up();

        $hiredAssignments = $hiredEmployee->payScheduleAssignments()->get();
        $undatedAssignments = $undatedEmployee->payScheduleAssignments()->get();
        $this->assertCount(1, $hiredAssignments);
        $this->assertCount(1, $undatedAssignments);
        $this->assertSame('2020-01-15', $hiredAssignments->first()->effective_from->toDateString());
        $this->assertSame('2000-01-01', $undatedAssignments->first()->effective_from->toDateString());
        // the migration stores Y-m-d while Eloquent stores Y-m-d 00:00:00, so the lookup on the date itself must still match
        $this->assertNotNull($hiredEmployee->findPayScheduleAssignmentOn(CarbonImmutable::parse('2020-01-15')));
        $this->assertNull($hiredEmployee->findPayScheduleAssignmentOn(CarbonImmutable::parse('2020-01-14')));
        $this->assertNotNull($undatedEmployee->findPayScheduleAssignmentOn(CarbonImmutable::parse('2000-01-01')));

        $this->seedMigration->up();

        $this->assertSame(2, EmployeePaySchedule::count());
        $this->assertSame(1, PaySchedule::count());
    }

    public function test_down_removes_the_schedule_and_its_assignments_when_it_has_no_periods(): void
    {
        Employee::factory()->create(['hire_date' => '2020-01-15']);
        $this->seedMigration->up();
        $this->assertSame(1, EmployeePaySchedule::count());

        $this->seedMigration->down();

        $this->assertSame(0, PaySchedule::count());
        $this->assertSame(0, EmployeePaySchedule::count());
    }

    public function test_down_keeps_the_schedule_and_assignments_when_it_has_a_period(): void
    {
        Employee::factory()->create(['hire_date' => '2020-01-15']);
        $this->seedMigration->up();
        PayPeriod::factory()->create(['pay_schedule_id' => $this->findSeededSchedule()->id]);

        $this->seedMigration->down();

        $this->assertSame(1, PaySchedule::count());
        $this->assertSame(1, EmployeePaySchedule::count());
    }
}
