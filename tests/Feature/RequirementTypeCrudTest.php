<?php

namespace Tests\Feature;

use App\Http\Controllers\RequirementTypeController;
use App\Http\Requests\StoreRequirementTypeRequest;
use App\Models\GradeLevel;
use App\Models\RequirementType;
use App\Models\StudentRequirement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\InteractsWithRequirements;
use Tests\TestCase;

class RequirementTypeCrudTest extends TestCase
{
    use InteractsWithRequirements;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFeeFixtures();
    }

    public function test_requirement_tables_have_expected_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('requirement_types', ['id', 'name', 'code', 'description', 'applies_to', 'is_required', 'is_active', 'display_order', 'created_at', 'updated_at']));
        $this->assertTrue(Schema::hasColumns('requirement_type_grade_level', ['requirement_type_id', 'grade_level_id']));
        $this->assertTrue(Schema::hasColumns('student_requirements', [
            'id', 'student_id', 'requirement_type_id', 'status', 'date_submitted', 'received_by_user_id', 'remarks', 'is_original',
            'file_path', 'file_name', 'file_mime', 'file_size', 'file_uploaded_at', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('student_requirement_events', ['id', 'student_requirement_id', 'user_id', 'old_status', 'new_status', 'changed_fields', 'created_at', 'updated_at']));
    }

    public function test_admin_creates_a_type_with_the_exact_shape(): void
    {
        $gradeLevelId = $this->findGradeLevelId(self::GRADE_8);
        $createResponse = $this->withToken($this->adminToken)
            ->postJson(self::REQUIREMENT_TYPES_URL, $this->buildTypePayload(['applies_to' => 'transferee', 'grade_level_ids' => [$gradeLevelId]]))
            ->assertCreated();

        $this->assertSame(self::TYPE_KEYS, array_keys($createResponse->json('requirement_type')));
        $createResponse->assertJsonPath('requirement_type.name', 'Baptismal Certificate')
            ->assertJsonPath('requirement_type.code', 'BAPT')
            ->assertJsonPath('requirement_type.applies_to', 'transferee')
            ->assertJsonPath('requirement_type.is_active', true)
            ->assertJsonPath('requirement_type.is_used', false)
            ->assertJsonPath('requirement_type.grade_levels', [['id' => $gradeLevelId, 'name' => self::GRADE_8, 'stage' => GradeLevel::STAGE_JHS]]);
        $this->assertDatabaseHas('requirement_types', ['code' => 'BAPT', 'display_order' => 7, 'is_active' => true]);
    }

    public function test_registrar_can_create_a_type_and_the_code_is_stored_upper_case(): void
    {
        $this->withToken($this->createRegistrarToken())
            ->postJson(self::REQUIREMENT_TYPES_URL, $this->buildTypePayload(['code' => '  bapt  ', 'grade_level_ids' => null]))
            ->assertCreated()
            ->assertJsonPath('requirement_type.code', 'BAPT')
            ->assertJsonPath('requirement_type.grade_levels', []);
    }

    public function test_create_rejects_an_invalid_payload(): void
    {
        $invalidPayloads = [
            'name' => ['', str_repeat('n', 151), ['x']],
            'code' => ['', str_repeat('c', 21)],
            'description' => [str_repeat('d', 1001)],
            'applies_to' => ['returning', 'ALL', ''],
            'is_required' => ['maybe', null],
            'display_order' => [-1, 10000, 'abc', null],
            'grade_level_ids' => ['5', ['a' => 1]],
        ];

        foreach ($invalidPayloads as $field => $invalidValues) {
            foreach ($invalidValues as $invalidValue) {
                $this->withToken($this->adminToken)
                    ->postJson(self::REQUIREMENT_TYPES_URL, $this->buildTypePayload([$field => $invalidValue]))
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors([$field]);
            }
        }

        foreach ([[self::MISSING_ID], ['abc']] as $invalidLevelIds) {
            $this->withToken($this->adminToken)
                ->postJson(self::REQUIREMENT_TYPES_URL, $this->buildTypePayload(['grade_level_ids' => $invalidLevelIds]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['grade_level_ids.0']);
        }

        $this->withToken($this->adminToken)
            ->postJson(self::REQUIREMENT_TYPES_URL, $this->buildTypePayload(['grade_level_ids' => [$this->findGradeLevelId(self::GRADE_7), $this->findGradeLevelId(self::GRADE_7)]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['grade_level_ids.1']);
        $this->assertDatabaseCount('requirement_types', 0);
    }

    public function test_create_rejects_a_taken_name_or_code_ignoring_case(): void
    {
        $this->createType(self::BAPTISMAL);

        $this->withToken($this->adminToken)
            ->postJson(self::REQUIREMENT_TYPES_URL, $this->buildTypePayload(['name' => 'BAPTISMAL certificate', 'code' => 'bapt']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', StoreRequirementTypeRequest::NAME_TAKEN_MESSAGE)
            ->assertJsonPath('errors.code.0', StoreRequirementTypeRequest::CODE_TAKEN_MESSAGE);
        $this->assertDatabaseCount('requirement_types', 1);
    }

    public function test_update_replaces_every_field_and_the_grade_levels(): void
    {
        $gradeLevelId = $this->findGradeLevelId(self::GRADE_11);
        $requirementType = $this->createType([...self::BAPTISMAL, 'description' => 'Old']);
        $requirementType->gradeLevels()->sync([$this->findGradeLevelId(self::GRADE_7)]);
        $updatePayload = $this->buildTypePayload(['name' => 'Medical Certificate', 'code' => 'med', 'description' => null, 'applies_to' => 'new', 'is_required' => false, 'display_order' => 3, 'grade_level_ids' => [$gradeLevelId]]);

        $this->withToken($this->adminToken)
            ->putJson(self::REQUIREMENT_TYPES_URL.'/'.$requirementType->id, $updatePayload)
            ->assertOk()
            ->assertJsonPath('requirement_type.code', 'MED')
            ->assertJsonPath('requirement_type.description', null)
            ->assertJsonPath('requirement_type.is_required', false)
            ->assertJsonPath('requirement_type.grade_levels.0.id', $gradeLevelId);

        $this->withToken($this->adminToken)
            ->putJson(self::REQUIREMENT_TYPES_URL.'/'.$requirementType->id, collect($updatePayload)->except('grade_level_ids')->all())
            ->assertOk()
            ->assertJsonPath('requirement_type.grade_levels', []);
        $this->assertDatabaseCount('requirement_type_grade_level', 0);
    }

    public function test_update_keeps_its_own_name_and_code_but_rejects_another_types(): void
    {
        $requirementType = $this->createType(self::BAPTISMAL);
        $this->createType(self::MEDICAL);

        $this->withToken($this->adminToken)
            ->putJson(self::REQUIREMENT_TYPES_URL.'/'.$requirementType->id, $this->buildTypePayload(['display_order' => 9]))
            ->assertOk();
        $this->withToken($this->adminToken)
            ->putJson(self::REQUIREMENT_TYPES_URL.'/'.$requirementType->id, $this->buildTypePayload(['name' => 'medical certificate', 'code' => 'Med']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'code']);
    }

    public function test_missing_type_returns_404_on_every_id_route(): void
    {
        $missingUrl = self::REQUIREMENT_TYPES_URL.'/'.self::MISSING_ID;

        $this->withToken($this->adminToken)->getJson($missingUrl)->assertNotFound();
        $this->withToken($this->adminToken)->putJson($missingUrl, $this->buildTypePayload())->assertNotFound();
        $this->withToken($this->adminToken)->putJson($missingUrl.'/deactivate')->assertNotFound();
        $this->withToken($this->adminToken)->putJson($missingUrl.'/reactivate')->assertNotFound();
        $this->withToken($this->adminToken)->deleteJson($missingUrl)->assertNotFound();
    }

    public function test_list_paginates_orders_searches_and_filters_by_status(): void
    {
        $this->createType(['name' => 'Late', 'code' => 'LATE', 'display_order' => 9]);
        $this->createType([...self::BAPTISMAL, 'display_order' => 1]);
        $this->createType([...self::MEDICAL, 'display_order' => 1, 'is_active' => false]);
        RequirementType::factory()->count(14)->create(['display_order' => 20]);

        $firstPage = $this->withToken($this->adminToken)->getJson(self::REQUIREMENT_TYPES_URL)->assertOk();
        $firstPage->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 2, 'per_page' => 15, 'total' => 17]);
        $this->assertSame(['BAPT', 'MED', 'LATE'], array_slice(array_column($firstPage->json('requirement_types'), 'code'), 0, 3));
        $this->assertCount(2, $this->withToken($this->adminToken)->getJson(self::REQUIREMENT_TYPES_URL.'?page=2')->json('requirement_types'));

        $this->withToken($this->adminToken)->getJson(self::REQUIREMENT_TYPES_URL.'?search=baptis')->assertOk()->assertJsonCount(1, 'requirement_types');
        $this->withToken($this->adminToken)->getJson(self::REQUIREMENT_TYPES_URL.'?search=med')->assertOk()->assertJsonPath('requirement_types.0.code', 'MED');
        $this->withToken($this->adminToken)->getJson(self::REQUIREMENT_TYPES_URL.'?status=inactive')->assertOk()->assertJsonCount(1, 'requirement_types');
        $this->withToken($this->adminToken)->getJson(self::REQUIREMENT_TYPES_URL.'?status=active')->assertOk()->assertJsonPath('meta.total', 16);
        $this->withToken($this->adminToken)->getJson(self::REQUIREMENT_TYPES_URL.'?status=gone')->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_show_returns_the_type(): void
    {
        $requirementType = $this->createType(self::BAPTISMAL);

        $showResponse = $this->withToken($this->adminToken)->getJson(self::REQUIREMENT_TYPES_URL.'/'.$requirementType->id)->assertOk();

        $this->assertSame(self::TYPE_KEYS, array_keys($showResponse->json('requirement_type')));
        $showResponse->assertJsonPath('requirement_type.id', $requirementType->id);
    }

    public function test_deactivate_and_reactivate_flip_the_flag(): void
    {
        $requirementType = $this->createType(self::BAPTISMAL);
        $typeUrl = self::REQUIREMENT_TYPES_URL.'/'.$requirementType->id;

        $this->withToken($this->adminToken)->putJson($typeUrl.'/deactivate')->assertOk()->assertJsonPath('requirement_type.is_active', false);
        $this->assertFalse($requirementType->fresh()->is_active);
        $this->withToken($this->adminToken)->putJson($typeUrl.'/reactivate')->assertOk()->assertJsonPath('requirement_type.is_active', true);
    }

    public function test_delete_unused_type_returns_204_and_removes_its_grade_levels(): void
    {
        $requirementType = $this->createType(self::BAPTISMAL);
        $requirementType->gradeLevels()->sync([$this->findGradeLevelId(self::GRADE_7)]);

        $this->withToken($this->adminToken)->deleteJson(self::REQUIREMENT_TYPES_URL.'/'.$requirementType->id)->assertNoContent();

        $this->assertDatabaseMissing('requirement_types', ['id' => $requirementType->id]);
        $this->assertDatabaseCount('requirement_type_grade_level', 0);
    }

    public function test_delete_used_type_returns_422_and_keeps_row(): void
    {
        $requirementType = $this->createType(self::BAPTISMAL);
        StudentRequirement::factory()->create(['requirement_type_id' => $requirementType->id]);

        $this->withToken($this->adminToken)
            ->deleteJson(self::REQUIREMENT_TYPES_URL.'/'.$requirementType->id)
            ->assertUnprocessable()
            ->assertExactJson(['message' => RequirementTypeController::USED_DELETE_MESSAGE]);
        $this->assertDatabaseHas('requirement_types', ['id' => $requirementType->id]);
    }

    public function test_used_type_reports_is_used_and_can_still_be_deactivated(): void
    {
        $requirementType = $this->createType(self::BAPTISMAL);
        StudentRequirement::factory()->create(['requirement_type_id' => $requirementType->id]);

        $this->withToken($this->adminToken)->getJson(self::REQUIREMENT_TYPES_URL)->assertOk()->assertJsonPath('requirement_types.0.is_used', true);
        $this->withToken($this->adminToken)->putJson(self::REQUIREMENT_TYPES_URL.'/'.$requirementType->id.'/deactivate')->assertOk()->assertJsonPath('requirement_type.is_used', true);
        $this->assertSame(1, DB::table('student_requirements')->count());
    }
}
