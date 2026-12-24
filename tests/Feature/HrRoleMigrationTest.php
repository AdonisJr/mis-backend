<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HrRoleMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION_FILE = 'migrations/2026_12_14_100000_seed_hr_role.php';

    public function test_hr_role_exists_on_a_fresh_database_without_seeding(): void
    {
        $this->assertSame([Role::HR, Role::EMPLOYEE], Role::orderBy('id')->pluck('name')->all());
    }

    public function test_rerunning_the_migration_adds_no_duplicate(): void
    {
        $this->loadMigration()->up();
        $this->loadMigration()->up();

        $this->assertSame(1, Role::where('name', Role::HR)->count());
    }

    public function test_down_keeps_an_assigned_role_and_removes_an_unassigned_one(): void
    {
        $hrUser = User::factory()->hr()->create();

        $this->loadMigration()->down();
        $this->assertSame(1, Role::where('name', Role::HR)->count());

        $hrUser->roles()->detach();
        $this->loadMigration()->down();
        $this->assertSame(0, Role::where('name', Role::HR)->count());
    }

    private function loadMigration(): Migration
    {
        return require database_path(self::MIGRATION_FILE);
    }
}
