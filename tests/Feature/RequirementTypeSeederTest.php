<?php

namespace Tests\Feature;

use App\Models\RequirementType;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RequirementTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RequirementTypeSeederTest extends TestCase
{
    use RefreshDatabase;

    private const SEEDED_CODES = ['PSA', 'F138', 'F137', 'ECCD', 'GMC', 'PHOTO'];

    public function test_seeder_creates_the_six_defaults_with_their_fields(): void
    {
        $this->seed(RequirementTypeSeeder::class);

        $this->assertSame(self::SEEDED_CODES, RequirementType::ordered()->pluck('code')->all());
        $this->assertSame(
            ['all', 'all', 'transferee', 'all', 'transferee', 'all'],
            RequirementType::ordered()->pluck('applies_to')->all(),
        );
        $this->assertSame([true, true, true, true, false, false], RequirementType::ordered()->pluck('is_required')->map(fn ($isRequired) => (bool) $isRequired)->all());
        $this->assertSame('PSA Birth Certificate', RequirementType::where('code', 'PSA')->value('name'));
        $this->assertSame([1, 2, 3, 4, 5, 6], RequirementType::ordered()->pluck('display_order')->all());
    }

    public function test_eccd_is_inactive_and_no_default_has_grade_levels(): void
    {
        $this->seed(RequirementTypeSeeder::class);

        $this->assertSame(['ECCD'], RequirementType::where('is_active', false)->pluck('code')->all());
        $this->assertSame(5, RequirementType::where('is_active', true)->count());
        $this->assertDatabaseCount('requirement_type_grade_level', 0);
    }

    public function test_reseeding_creates_no_duplicates_and_keeps_edits(): void
    {
        $this->seed(RequirementTypeSeeder::class);
        RequirementType::where('code', 'PSA')->update(['name' => 'Birth Certificate (edited)', 'display_order' => 40]);
        RequirementType::where('code', 'ECCD')->first()->forceFill(['is_active' => true])->save();
        // an admin type that already owns a default name under another code is not duplicated
        RequirementType::where('code', 'PHOTO')->delete();
        RequirementType::factory()->create(['name' => '2X2 id photo', 'code' => 'IDPH']);

        $this->seed(RequirementTypeSeeder::class);

        $this->assertSame(5 + 1, RequirementType::count());
        $this->assertSame('Birth Certificate (edited)', RequirementType::where('code', 'PSA')->value('name'));
        $this->assertSame(40, RequirementType::where('code', 'PSA')->value('display_order'));
        $this->assertTrue((bool) RequirementType::where('code', 'ECCD')->value('is_active'));
        $this->assertDatabaseMissing('requirement_types', ['code' => 'PHOTO']);
    }

    public function test_database_seeder_seeds_the_requirement_types(): void
    {
        config(['auth.seed_admin.email' => 'seed@school.test', 'auth.seed_admin.password' => 'secret-pass-1']);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(6, RequirementType::count());
    }
}
