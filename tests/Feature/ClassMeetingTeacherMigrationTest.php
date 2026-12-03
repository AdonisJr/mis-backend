<?php

namespace Tests\Feature;

use App\Models\ClassMeeting;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ClassMeetingTeacherMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_adds_nullable_teacher_id_and_existing_meetings_inherit(): void
    {
        $meeting = ClassMeeting::factory()->create();
        $teacherMigration = $this->loadTeacherMigration();

        $teacherMigration->down();

        $this->assertFalse(Schema::hasColumn('class_meetings', 'teacher_id'));
        $this->assertDatabaseHas('class_meetings', ['id' => $meeting->id]);

        $teacherMigration->up();

        $this->assertTrue(Schema::hasColumn('class_meetings', 'teacher_id'));
        $this->assertNull(ClassMeeting::findOrFail($meeting->id)->teacher_id);
    }

    public function test_rollback_drops_teacher_id_and_keeps_meetings(): void
    {
        ClassMeeting::factory()->overriddenBy(User::factory()->teacher()->create())->create();
        $teacherMigration = $this->loadTeacherMigration();

        $teacherMigration->down();

        $this->assertFalse(Schema::hasColumn('class_meetings', 'teacher_id'));
        $this->assertDatabaseCount('class_meetings', 1);

        $teacherMigration->up();

        $this->assertTrue(Schema::hasColumn('class_meetings', 'teacher_id'));
    }

    private function loadTeacherMigration(): Migration
    {
        return require glob(database_path('migrations/*_add_teacher_id_to_class_meetings_table.php'))[0];
    }
}
