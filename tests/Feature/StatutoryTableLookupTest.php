<?php

namespace Tests\Feature;

use App\Models\StatutoryTableVersion;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithStatutoryTables;
use Tests\TestCase;

class StatutoryTableLookupTest extends TestCase
{
    use InteractsWithStatutoryTables;
    use RefreshDatabase;

    private function findInForceId(string $agency, string $payDate): ?int
    {
        return StatutoryTableVersion::findInForce($agency, Carbon::parse($payDate))?->id;
    }

    public function test_start_date_is_inclusive_after_an_activation(): void
    {
        $seededVersion = $this->findSeededVersion('sss');
        $newVersionId = $this->copySeededVersion('sss', ['effective_to' => null])->assertCreated()->json('statutory_table.id');
        $this->activateVersionById($newVersionId)->assertOk();

        $this->assertSame($seededVersion->id, $this->findInForceId('sss', '2026-12-31'));
        $this->assertSame($newVersionId, $this->findInForceId('sss', '2027-01-01'));
        $this->assertSame($newVersionId, $this->findInForceId('sss', '2031-06-15'));
    }

    public function test_a_bounded_active_version_is_in_force_only_inside_its_range(): void
    {
        $seededVersion = $this->findSeededVersion('philhealth');
        $boundedVersionId = $this->copySeededVersion('philhealth')->assertCreated()->json('statutory_table.id');
        $this->activateVersionById($boundedVersionId)->assertOk();
        $nextVersionId = $this->copySeededVersion('philhealth', ['effective_from' => self::TEST_NEXT_FROM, 'effective_to' => null])->assertCreated()->json('statutory_table.id');
        $this->activateVersionById($nextVersionId)->assertOk();

        $this->assertSame($seededVersion->id, $this->findInForceId('philhealth', '2026-12-31'));
        $this->assertSame($boundedVersionId, $this->findInForceId('philhealth', '2027-01-01'));
        $this->assertSame($boundedVersionId, $this->findInForceId('philhealth', '2027-12-31'));
        $this->assertSame($nextVersionId, $this->findInForceId('philhealth', '2028-01-01'));
    }

    public function test_drafts_are_never_in_force(): void
    {
        $seededVersion = $this->findSeededVersion('pagibig');
        $this->copySeededVersion('pagibig')->assertCreated();

        $this->assertSame($seededVersion->id, $this->findInForceId('pagibig', '2027-06-01'));
        $this->assertNull(StatutoryTableVersion::findInForce('pagibig', Carbon::parse('2024-01-31')));
    }

    public function test_a_date_before_the_first_version_has_no_table(): void
    {
        $this->assertNull($this->findInForceId('sss', '2024-12-31'));
        $this->assertNull($this->findInForceId('philhealth', '2023-12-31'));
        $this->assertNull($this->findInForceId('bir_withholding', '2022-12-31'));
        $this->assertNotNull($this->findInForceId('bir_withholding', '2023-01-01'));
    }
}
