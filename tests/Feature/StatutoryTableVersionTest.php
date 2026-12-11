<?php

namespace Tests\Feature;

use App\Http\Controllers\StatutoryTableController;
use App\Http\Requests\StoreStatutoryTableVersionRequest;
use App\Models\SssContributionBracket;
use App\Models\StatutoryTableVersion;
use App\Models\WithholdingTaxBracket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithStatutoryTables;
use Tests\TestCase;

class StatutoryTableVersionTest extends TestCase
{
    use InteractsWithStatutoryTables;
    use RefreshDatabase;

    private function createDraftId(string $agency, array $overrides = []): int
    {
        return $this->copySeededVersion($agency, $overrides)->assertCreated()->json('statutory_table.id');
    }

    private function putVersion(int $versionId, array $payload): TestResponse
    {
        return $this->withToken($this->resolveStatutoryToken())->putJson(self::STATUTORY_TABLES_URL.'/'.$versionId, $payload);
    }

    public function test_list_returns_keys_filters_meta_and_order(): void
    {
        $draftVersions = StatutoryTableVersion::factory()->count(3)->withRows()->create();
        StatutoryTableVersion::factory()->forAgency('pagibig')->withRows()->create();

        $listResponse = $this->withToken($this->resolveStatutoryToken())->getJson(self::STATUTORY_TABLES_URL)->assertOk()->assertJsonPath('meta.total', 8);

        $this->assertSame(self::VERSION_KEYS, array_keys($listResponse->json('statutory_tables.0')));
        $this->assertSame(self::PAGE_META_KEYS, array_keys($listResponse->json('meta')));
        $expectedOrder = $draftVersions->sortByDesc('effective_from')->pluck('id')->all();
        $this->assertSame($expectedOrder, array_slice(collect($listResponse->json('statutory_tables'))->where('agency', 'sss')->pluck('id')->all(), 0, 3));
        $this->withToken($this->resolveStatutoryToken())->getJson(self::STATUTORY_TABLES_URL.'?agency=sss')->assertJsonPath('meta.total', 4);
        $this->withToken($this->resolveStatutoryToken())->getJson(self::STATUTORY_TABLES_URL.'?status=draft')->assertJsonPath('meta.total', 4);
        $this->withToken($this->resolveStatutoryToken())->getJson(self::STATUTORY_TABLES_URL.'?status=active&agency=sss')->assertJsonPath('meta.total', 1);
    }

    public function test_list_rejects_an_unknown_agency_and_status(): void
    {
        $this->withToken($this->resolveStatutoryToken())->getJson(self::STATUTORY_TABLES_URL.'?agency=gsis')->assertUnprocessable()->assertJsonValidationErrors('agency');
        $this->withToken($this->resolveStatutoryToken())->getJson(self::STATUTORY_TABLES_URL.'?status=bogus')->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_show_returns_the_detail_keys(): void
    {
        $version = $this->findSeededVersion('philhealth');

        $showResponse = $this->withToken($this->resolveStatutoryToken())->getJson(self::STATUTORY_TABLES_URL.'/'.$version->id)->assertOk();

        $this->assertSame(self::DETAIL_KEYS, array_keys($showResponse->json('statutory_table')));
        $showResponse->assertJsonPath('statutory_table.status', 'active')->assertJsonPath('statutory_table.is_active', true)->assertJsonPath('statutory_table.is_editable', false);
    }

    public function test_show_returns_the_row_keys_of_every_agency(): void
    {
        $expectedRowCounts = ['sss' => 61, 'philhealth' => 1, 'pagibig' => 1, 'bir_withholding' => 30];

        foreach (self::AGENCY_ROW_KEYS as $agency => $rowKeys) {
            $rows = $this->withToken($this->resolveStatutoryToken())->getJson(self::STATUTORY_TABLES_URL.'/'.$this->findSeededVersion($agency)->id)->assertOk()->json('statutory_table.rows');

            $this->assertCount($expectedRowCounts[$agency], $rows, $agency);
            $this->assertSame($rowKeys, array_keys($rows[0]), $agency);
        }
    }

    public function test_copy_from_previous_creates_a_draft_with_the_same_rows(): void
    {
        $seededVersion = $this->findSeededVersion('sss');
        $seededRows = $this->withToken($this->resolveStatutoryToken())->getJson(self::STATUTORY_TABLES_URL.'/'.$seededVersion->id)->json('statutory_table.rows');

        $createResponse = $this->copySeededVersion('sss')->assertCreated();

        $this->assertSame(self::DETAIL_KEYS, array_keys($createResponse->json('statutory_table')));
        $createResponse->assertJsonPath('statutory_table.agency', 'sss')
            ->assertJsonPath('statutory_table.status', 'draft')
            ->assertJsonPath('statutory_table.effective_from', self::TEST_FROM)
            ->assertJsonPath('statutory_table.effective_to', self::TEST_TO)
            ->assertJsonPath('statutory_table.source_circular', self::TEST_CIRCULAR)
            ->assertJsonPath('statutory_table.is_editable', true)
            ->assertJsonPath('statutory_table.activated_at', null)
            ->assertJsonPath('statutory_table.rows', $seededRows);
        $this->assertSame('active', $seededVersion->fresh()->status);
        $this->assertNull($seededVersion->fresh()->effective_to);
        $this->assertSame(122, SssContributionBracket::count());
    }

    public function test_create_rejects_invalid_input(): void
    {
        $invalidCases = [
            'copy_from_version_id' => ['copy_from_version_id' => null],
            'unknown copy' => ['copy_from_version_id' => self::UNKNOWN_ID, 'expected' => 'copy_from_version_id'],
            'effective_from' => ['effective_from' => '2027-13-01'],
            'effective_to' => ['effective_to' => '2026-12-31'],
            'source_circular' => ['source_circular' => null],
            'long circular' => ['source_circular' => str_repeat('c', 256), 'expected' => 'source_circular'],
        ];

        foreach ($invalidCases as $caseName => $overrides) {
            $expectedKey = $overrides['expected'] ?? array_key_first($overrides);
            unset($overrides['expected']);

            $this->copySeededVersion('sss', $overrides)->assertUnprocessable()->assertJsonValidationErrors($expectedKey);
        }

        $this->assertSame(1, StatutoryTableVersion::where('agency', 'sss')->count());
    }

    public function test_create_refuses_overlap_and_accepts_the_day_after(): void
    {
        $this->copySeededVersion('sss')->assertCreated();

        $this->copySeededVersion('sss', ['effective_from' => '2027-12-31', 'effective_to' => null])->assertUnprocessable()->assertJsonPath('errors.effective_from.0', StoreStatutoryTableVersionRequest::OVERLAP_MESSAGE);
        $this->copySeededVersion('sss', ['effective_from' => '2027-06-01', 'effective_to' => '2027-07-31'])->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        $this->copySeededVersion('sss', ['effective_from' => self::TEST_NEXT_FROM, 'effective_to' => null])->assertCreated();
        $this->copySeededVersion('sss', ['effective_from' => '2029-01-01', 'effective_to' => null])->assertUnprocessable()->assertJsonValidationErrors('effective_from');
    }

    public function test_update_draft_replaces_header_and_rows(): void
    {
        $draftId = $this->createDraftId('sss');

        $updateResponse = $this->putVersion($draftId, $this->buildUpdatePayload('sss', ['effective_from' => '2027-02-01', 'effective_to' => '2027-11-30']))->assertOk();

        $this->assertSame(self::DETAIL_KEYS, array_keys($updateResponse->json('statutory_table')));
        $updateResponse->assertJsonPath('statutory_table.effective_from', '2027-02-01')
            ->assertJsonPath('statutory_table.effective_to', '2027-11-30')
            ->assertJsonPath('statutory_table.source_circular', 'Updated Circular')
            ->assertJsonCount(3, 'statutory_table.rows');
        $this->assertSame(['0.00', '10000.00', '20000.00'], array_column($updateResponse->json('statutory_table.rows'), 'range_from'));
        $this->assertSame(3, StatutoryTableVersion::findOrFail($draftId)->listRows()->count());
    }

    public function test_update_rejects_invalid_rows(): void
    {
        $draftIds = [];
        foreach (array_keys(self::AGENCY_ROW_KEYS) as $agency) {
            $draftIds[$agency] = $this->createDraftId($agency);
        }

        foreach ($this->buildInvalidRowCases() as $caseName => [$agency, $rows, $expectedKey]) {
            $this->putVersion($draftIds[$agency], $this->buildUpdatePayload($agency, ['rows' => $rows]))->assertUnprocessable()->assertJsonValidationErrors($expectedKey);
        }

        $this->assertSame(61, StatutoryTableVersion::findOrFail($draftIds['sss'])->listRows()->count());
        $this->assertSame(30, StatutoryTableVersion::findOrFail($draftIds['bir_withholding'])->listRows()->count());
    }

    /**
     * @return array<string, array{0: string, 1: array<int, mixed>, 2: string}>
     */
    private function buildInvalidRowCases(): array
    {
        $sssRows = $this->buildRowsPayload('sss');
        $birRows = $this->buildRowsPayload('bir_withholding');
        $philHealthRow = $this->buildRowsPayload('philhealth')[0];
        $pagIbigRow = $this->buildRowsPayload('pagibig')[0];

        return [
            'empty rows' => ['sss', [], 'rows'],
            'too many rows' => ['sss', array_fill(0, 201, $sssRows[0]), 'rows'],
            'first bracket not at zero' => ['sss', [[...$sssRows[0], 'range_from' => '1.00'], $sssRows[1], $sssRows[2]], 'rows.0.range_from'],
            'gap between brackets' => ['sss', [$sssRows[0], [...$sssRows[1], 'range_from' => '10000.05'], $sssRows[2]], 'rows.1.range_from'],
            'open middle bracket' => ['sss', [[...$sssRows[0], 'range_to' => null], $sssRows[1], $sssRows[2]], 'rows.0.range_to'],
            'closed last bracket' => ['sss', [$sssRows[0], $sssRows[1], [...$sssRows[2], 'range_to' => '30000.00']], 'rows.2.range_to'],
            'three decimal money' => ['sss', [[...$sssRows[0], 'msc' => '5000.005'], $sssRows[1], $sssRows[2]], 'rows.0.msc'],
            'negative money' => ['sss', [[...$sssRows[0], 'ec' => '-1.00'], $sssRows[1], $sssRows[2]], 'rows.0.ec'],
            'missing frequency' => ['bir_withholding', array_slice($birRows, 0, 4), 'rows'],
            'excess over above start' => ['bir_withholding', [...array_slice($birRows, 0, 4), [...$birRows[4], 'excess_over' => '5.00']], 'rows.4.excess_over'],
            'unknown frequency' => ['bir_withholding', [...$birRows, [...$birRows[0], 'frequency' => 'hourly']], 'rows.5.frequency'],
            'ceiling not above floor' => ['philhealth', [[...$philHealthRow, 'income_ceiling' => '10000.00']], 'rows.0.income_ceiling'],
            'rate above 100' => ['philhealth', [[...$philHealthRow, 'rate_percent' => '101.00']], 'rows.0.rate_percent'],
            'two philhealth rows' => ['philhealth', [$philHealthRow, $philHealthRow], 'rows'],
            'fund salary not above low ceiling' => ['pagibig', [[...$pagIbigRow, 'max_fund_salary' => '1500.00']], 'rows.0.max_fund_salary'],
        ];
    }

    public function test_update_refuses_an_overlap(): void
    {
        $this->createDraftId('sss');
        $laterDraftId = $this->createDraftId('sss', ['effective_from' => self::TEST_NEXT_FROM, 'effective_to' => '2028-12-31']);

        $this->putVersion($laterDraftId, $this->buildUpdatePayload('sss', ['effective_from' => '2027-12-31', 'effective_to' => '2028-12-31']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.effective_from.0', StoreStatutoryTableVersionRequest::OVERLAP_MESSAGE);
        $this->assertSame(self::TEST_NEXT_FROM, StatutoryTableVersion::findOrFail($laterDraftId)->effective_from->toDateString());
    }

    public function test_update_of_an_active_version_is_refused(): void
    {
        $seededVersion = $this->findSeededVersion('sss');

        $this->putVersion($seededVersion->id, $this->buildUpdatePayload('sss'))
            ->assertUnprocessable()
            ->assertExactJson(['message' => StatutoryTableController::NOT_EDITABLE_MESSAGE]);
        $this->assertSame(61, $seededVersion->fresh()->listRows()->count());
        $this->assertNull($seededVersion->fresh()->effective_to);
        $this->assertSame('SSS Circular No. 2024-006', $seededVersion->fresh()->source_circular);
    }

    public function test_delete_draft_removes_rows(): void
    {
        $draftId = $this->createDraftId('bir_withholding');

        $this->withToken($this->resolveStatutoryToken())->deleteJson(self::STATUTORY_TABLES_URL.'/'.$draftId)->assertNoContent();

        $this->assertDatabaseMissing('statutory_table_versions', ['id' => $draftId]);
        $this->assertDatabaseMissing('withholding_tax_brackets', ['statutory_table_version_id' => $draftId]);
        $this->assertSame(30, WithholdingTaxBracket::count());
    }

    public function test_delete_of_an_active_version_is_refused(): void
    {
        $seededVersion = $this->findSeededVersion('pagibig');

        $this->withToken($this->resolveStatutoryToken())->deleteJson(self::STATUTORY_TABLES_URL.'/'.$seededVersion->id)
            ->assertUnprocessable()
            ->assertExactJson(['message' => StatutoryTableController::NOT_EDITABLE_MESSAGE]);
        $this->assertDatabaseHas('statutory_table_versions', ['id' => $seededVersion->id]);
    }

    public function test_activate_closes_the_open_predecessor_and_activates_the_draft(): void
    {
        $seededVersion = $this->findSeededVersion('sss');
        $draftId = $this->createDraftId('sss', ['effective_to' => null]);

        $activateResponse = $this->activateVersionById($draftId)->assertOk();

        $this->assertSame(self::DETAIL_KEYS, array_keys($activateResponse->json('statutory_table')));
        $activateResponse->assertJsonPath('statutory_table.status', 'active')->assertJsonPath('statutory_table.is_active', true)->assertJsonPath('statutory_table.is_editable', false);
        $this->assertNotNull($activateResponse->json('statutory_table.activated_at'));
        $this->assertSame('2026-12-31', $seededVersion->fresh()->effective_to->toDateString());
    }

    public function test_activate_refusals(): void
    {
        $this->activateVersionById($this->findSeededVersion('sss')->id)->assertUnprocessable()->assertExactJson(['message' => StatutoryTableController::ALREADY_ACTIVE_MESSAGE]);

        $earlierDraftId = $this->createDraftId('sss', ['effective_from' => '2024-06-01', 'effective_to' => '2024-12-31']);
        $this->activateVersionById($earlierDraftId)->assertUnprocessable()->assertExactJson(['message' => StatutoryTableController::ACTIVATE_ORDER_MESSAGE]);

        StatutoryTableVersion::factory()->active()->withRows()->create(['effective_from' => '2090-01-01', 'effective_to' => '2090-12-31']);
        $overlappingDraft = StatutoryTableVersion::factory()->withRows()->create(['effective_from' => '2090-06-01', 'effective_to' => '2090-12-31']);
        $this->activateVersionById($overlappingDraft->id)->assertUnprocessable()->assertExactJson(['message' => StoreStatutoryTableVersionRequest::OVERLAP_MESSAGE]);

        $this->assertSame('draft', $overlappingDraft->fresh()->status);
        $this->assertNull($this->findSeededVersion('sss')->effective_to);
        $this->assertSame('draft', StatutoryTableVersion::findOrFail($earlierDraftId)->status);
    }

    public function test_unknown_versions_return_404(): void
    {
        $unknownUrl = self::STATUTORY_TABLES_URL.'/'.self::UNKNOWN_ID;

        $this->withToken($this->resolveStatutoryToken())->getJson($unknownUrl)->assertNotFound();
        $this->putVersion(self::UNKNOWN_ID, $this->buildUpdatePayload('sss'))->assertNotFound();
        $this->withToken($this->resolveStatutoryToken())->deleteJson($unknownUrl)->assertNotFound();
        $this->activateVersionById(self::UNKNOWN_ID)->assertNotFound();
    }

    public function test_payroll_lock_is_off_and_editable_follows_the_status(): void
    {
        $draftVersion = StatutoryTableVersion::factory()->create();
        $activeVersion = StatutoryTableVersion::factory()->active()->create();

        $this->assertFalse($draftVersion->isLockedByPayroll());
        $this->assertTrue($draftVersion->isEditable());
        $this->assertFalse($activeVersion->isLockedByPayroll());
        $this->assertFalse($activeVersion->isEditable());
    }
}
