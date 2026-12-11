<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EmployeeBackfillMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION_FILE = 'migrations/2026_12_14_100011_backfill_employees_from_staff_users.php';

    private function loadMigration(): Migration
    {
        return require database_path(self::MIGRATION_FILE);
    }

    public function test_one_linked_row_per_staff_user_in_id_order_and_mobile_users_are_skipped(): void
    {
        $adminUser = User::factory()->admin()->create(['name' => 'Ana Admin']);
        User::factory()->studentAccount()->create();
        $registrarUser = User::factory()->registrar()->create(['name' => 'Rey Registrar']);
        User::factory()->parentAccount()->create();
        $hrUser = User::factory()->hr()->create(['name' => 'Hana Hr']);

        $this->loadMigration()->up();

        $this->assertSame(3, Employee::count());
        $this->assertSame(
            [$adminUser->id, $registrarUser->id, $hrUser->id],
            Employee::orderBy('employee_no')->pluck('user_id')->all(),
        );
        $this->assertSame(['EMP-0001', 'EMP-0002', 'EMP-0003'], Employee::orderBy('id')->pluck('employee_no')->all());
        $this->assertSame(3, (int) DB::table('receipt_counters')->where('series', 'employee')->value('last_number'));
    }

    public function test_names_are_split_by_comma_by_words_and_for_a_single_word(): void
    {
        $commaUser = User::factory()->registrar()->create(['name' => 'Dela Cruz, Juan Santos']);
        $wordsUser = User::factory()->registrar()->create(['name' => 'Maria Luisa Reyes']);
        $singleUser = User::factory()->registrar()->create(['name' => 'Cher']);

        $this->loadMigration()->up();

        $this->assertSame(['Dela Cruz', 'Juan Santos'], [$commaUser->employee->last_name, $commaUser->employee->first_name]);
        $this->assertSame(['Reyes', 'Maria Luisa'], [$wordsUser->employee->last_name, $wordsUser->employee->first_name]);
        $this->assertSame(['Cher', ''], [$singleUser->employee->last_name, $singleUser->employee->first_name]);
    }

    public function test_rerunning_adds_nothing(): void
    {
        User::factory()->registrar()->create();
        $this->loadMigration()->up();
        $this->loadMigration()->up();

        $this->assertSame(1, Employee::count());
        $newStaffUser = User::factory()->cashier()->create();
        $this->loadMigration()->up();
        $this->assertSame(2, Employee::count());
        $this->assertSame('EMP-0002', $newStaffUser->employee->employee_no);
    }

    public function test_contact_is_copied_and_the_status_is_active(): void
    {
        $staffUser = User::factory()->registrar()->create(['contact' => '09171234567']);

        $this->loadMigration()->up();

        $backfilledEmployee = $staffUser->employee;
        $this->assertSame('09171234567', $backfilledEmployee->contact);
        $this->assertSame(Employee::STATUS_ACTIVE, $backfilledEmployee->employment_status);
        $this->assertNull($backfilledEmployee->employment_type);
        $this->assertNull($backfilledEmployee->hire_date);
    }

    public function test_rollback_deletes_only_untouched_rows(): void
    {
        $editedUser = User::factory()->registrar()->create();
        $auditedUser = User::factory()->registrar()->create();
        $untouchedUser = User::factory()->registrar()->create();
        $this->loadMigration()->up();
        DB::table('employees')->where('user_id', $editedUser->id)->update(['updated_at' => now()->addMinute()]);
        EmployeeAuditLog::create([
            'employee_id' => $auditedUser->employee->id,
            'actor_user_id' => $editedUser->id,
            'action' => EmployeeAuditLog::ACTION_VIEW_SENSITIVE,
            'changed_fields' => ['tin'],
        ]);

        $this->loadMigration()->down();

        $this->assertSame([$editedUser->id, $auditedUser->id], Employee::orderBy('id')->pluck('user_id')->all());
        $this->assertNull($untouchedUser->fresh()->employee);
        $this->assertSame(1, DB::table('receipt_counters')->where('series', 'employee')->count());
    }

    public function test_rollback_drops_the_counter_when_no_employee_remains(): void
    {
        User::factory()->registrar()->count(2)->create();
        $this->loadMigration()->up();

        $this->loadMigration()->down();

        $this->assertSame(0, Employee::count());
        $this->assertSame(0, DB::table('receipt_counters')->where('series', 'employee')->count());
    }

    public function test_a_255_character_single_word_name_is_cut_to_100_characters(): void
    {
        $longNameUser = User::factory()->registrar()->create(['name' => str_repeat('a', 255)]);

        $this->loadMigration()->up();

        $this->assertSame(str_repeat('a', 100), $longNameUser->employee->last_name);
        $this->assertSame('', $longNameUser->employee->first_name);
    }
}
