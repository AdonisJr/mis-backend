<?php

namespace Tests\Feature;

use App\Models\GradeLevel;
use App\Models\Subject;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SubjectSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubjectSeederTest extends TestCase
{
    use RefreshDatabase;

    private const JHS_SUBJECT_COUNT = 8;

    private const SHS_SUBJECT_COUNT = 58;

    private const EDITED_NAME = 'English (edited by admin)';

    public function test_seeder_creates_jhs_and_shs_subjects(): void
    {
        $this->seed(SubjectSeeder::class);

        $subjects = Subject::all();
        $this->assertCount(self::JHS_SUBJECT_COUNT, $subjects->filter(fn (Subject $subject) => $subject->getStage() === GradeLevel::STAGE_JHS));
        $this->assertCount(self::SHS_SUBJECT_COUNT, $subjects->filter(fn (Subject $subject) => $subject->getStage() === GradeLevel::STAGE_SHS));
        $this->assertTrue($subjects->every(fn (Subject $subject) => $subject->is_active));
    }

    public function test_seeded_subjects_have_a_weight_group_allowed_for_their_type(): void
    {
        $this->seed(SubjectSeeder::class);

        foreach (Subject::all() as $subject) {
            $this->assertContains($subject->weight_group, Subject::TYPE_WEIGHT_GROUPS[$subject->type], $subject->code);
        }
    }

    public function test_seeded_weights_follow_deped_groups(): void
    {
        $this->seed(SubjectSeeder::class);

        $this->assertSame(Subject::WEIGHT_GROUP_JHS_SCIENCE_MATH, Subject::where('code', 'MATH')->value('weight_group'));
        $this->assertSame(Subject::WEIGHT_GROUP_JHS_MAPEH_EPP_TLE, Subject::where('code', 'MAPEH')->value('weight_group'));
        $this->assertSame(Subject::WEIGHT_GROUP_SHS_ACADEMIC_IMMERSION_RESEARCH, Subject::where('code', 'WORKIMM')->value('weight_group'));
        $this->assertSame(Subject::TYPE_SHS_APPLIED, Subject::where('code', 'PR1')->value('type'));
    }

    public function test_reseeding_creates_no_duplicates_and_keeps_admin_edits(): void
    {
        $this->seed(SubjectSeeder::class);
        $subjectCount = Subject::count();
        Subject::where('code', 'ENG')->update(['name' => self::EDITED_NAME, 'is_active' => false]);

        $this->seed(SubjectSeeder::class);

        $this->assertSame($subjectCount, Subject::count());
        $englishSubject = Subject::where('code', 'ENG')->firstOrFail();
        $this->assertSame(self::EDITED_NAME, $englishSubject->name);
        $this->assertFalse($englishSubject->is_active);
    }

    public function test_seeder_skips_a_code_that_exists_in_another_case(): void
    {
        Subject::factory()->create(['code' => 'math']);

        $this->seed(SubjectSeeder::class);

        $this->assertSame(1, Subject::whereRaw('LOWER(code) = ?', ['math'])->count());
    }

    public function test_database_seeder_seeds_subjects(): void
    {
        config(['auth.seed_admin.email' => 'admin@gmail.com', 'auth.seed_admin.password' => '123']);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(self::JHS_SUBJECT_COUNT + self::SHS_SUBJECT_COUNT, Subject::count());
    }
}
