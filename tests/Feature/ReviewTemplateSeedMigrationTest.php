<?php

namespace Tests\Feature;

use App\Models\ReviewCycleTemplate;
use App\Models\ReviewTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReviewTemplateSeedMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION_PATH = 'migrations/2026_12_25_100010_seed_review_templates.php';

    private function loadSeedMigration(): Migration
    {
        return require database_path(self::MIGRATION_PATH);
    }

    public function test_up_skips_a_template_whose_name_exists_in_another_case(): void
    {
        ReviewTemplate::withSameName('Teaching staff review')->update(['name' => 'TEACHING STAFF REVIEW']);
        ReviewTemplate::withSameName('Non-teaching staff review')->delete();

        $this->loadSeedMigration()->up();

        $this->assertSame(1, ReviewTemplate::withSameName('teaching staff review')->count());
        $this->assertSame(1, ReviewTemplate::withSameName('non-teaching staff review')->count());
        $this->assertSame(2, ReviewTemplate::count());
        $this->assertSame(8, DB::table('review_template_criteria')->count());
    }

    public function test_down_removes_the_unused_seed_and_keeps_a_used_one(): void
    {
        $usedTemplate = ReviewTemplate::withSameName('Teaching staff review')->firstOrFail();
        ReviewCycleTemplate::factory()->create(['review_template_id' => $usedTemplate->id]);

        $this->loadSeedMigration()->down();

        $this->assertSame(1, ReviewTemplate::count());
        $this->assertTrue(ReviewTemplate::whereKey($usedTemplate->id)->exists());
        $this->assertSame(4, $usedTemplate->criteria()->count());
    }
}
