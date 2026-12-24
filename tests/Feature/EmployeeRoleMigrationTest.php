<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeRoleMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION_FILE = 'migrations/2026_12_24_100000_seed_employee_role.php';

    public function test_employee_role_exists_on_a_fresh_database_without_seeding(): void
    {
        $this->assertSame(1, Role::where('name', Role::EMPLOYEE)->count());
    }

    public function test_rerunning_the_migration_adds_no_duplicate(): void
    {
        $this->loadMigration()->up();
        $this->loadMigration()->up();

        $this->assertSame(1, Role::where('name', Role::EMPLOYEE)->count());
    }

    public function test_down_keeps_an_assigned_role_and_removes_an_unassigned_one(): void
    {
        $employeeUser = User::factory()->employee()->create();

        $this->loadMigration()->down();
        $this->assertSame(1, Role::where('name', Role::EMPLOYEE)->count());

        $employeeUser->roles()->detach();
        $this->loadMigration()->down();
        $this->assertSame(0, Role::where('name', Role::EMPLOYEE)->count());
    }

    private function loadMigration(): Migration
    {
        return require database_path(self::MIGRATION_FILE);
    }
}
