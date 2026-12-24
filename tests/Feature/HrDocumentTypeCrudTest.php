<?php

namespace Tests\Feature;

use App\Http\Controllers\HrDocumentTypeController;
use App\Http\Requests\StoreHrDocumentTypeRequest;
use App\Models\EmployeeDocument;
use App\Models\HrDocumentType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithHr;
use Tests\TestCase;

class HrDocumentTypeCrudTest extends TestCase
{
    use InteractsWithHr;
    use RefreshDatabase;

    private const SEEDED_NAMES = [
        'Contract', 'Diploma / TOR', 'Medical Certificate', 'Memo', 'NBI Clearance', 'Pag-IBIG MDF',
        'PhilHealth MDR', 'PRC License', 'PSA Birth Certificate', 'Resume', 'SSS E-1', 'TIN ID',
    ];

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    public function test_the_twelve_seeded_types_are_listed(): void
    {
        $listedNames = $this->withToken($this->hrToken)->getJson(self::DOCUMENT_TYPES_URL)->assertOk()->assertJsonPath('meta.total', 12)->json('document_types.*.name');

        $this->assertEqualsCanonicalizing(self::SEEDED_NAMES, $listedNames);
        $this->withToken($this->hrToken)->getJson(self::DOCUMENT_TYPES_URL.'?search=tor')->assertJsonPath('meta.total', 1);
        $this->withToken($this->hrToken)->getJson(self::DOCUMENT_TYPES_URL.'?status=inactive')->assertJsonPath('meta.total', 0);
    }

    public function test_show_returns_the_exact_keys(): void
    {
        $documentType = HrDocumentType::factory()->create(['description' => 'Signed copy']);

        $showResponse = $this->withToken($this->hrToken)->getJson(self::DOCUMENT_TYPES_URL.'/'.$documentType->id)->assertOk();

        $this->assertSame(self::CATALOG_KEYS, array_keys($showResponse->json('document_type')));
        $showResponse->assertJsonPath('document_type.description', 'Signed copy');
    }

    public function test_create_returns_201(): void
    {
        $this->withToken($this->hrToken)
            ->postJson(self::DOCUMENT_TYPES_URL, ['name' => 'Barangay Clearance', 'description' => 'Valid for one year'])
            ->assertCreated()
            ->assertJsonPath('document_type.name', 'Barangay Clearance')
            ->assertJsonPath('document_type.is_active', true)
            ->assertJsonPath('document_type.is_used', false);
    }

    public function test_hr_creates_and_updates_the_employee_visibility_flag(): void
    {
        $createResponse = $this->withToken($this->hrToken)->postJson(self::DOCUMENT_TYPES_URL, ['name' => 'Payslip Copy', 'is_employee_visible' => true])
            ->assertCreated()
            ->assertJsonPath('document_type.is_employee_visible', true);
        $typeUrl = self::DOCUMENT_TYPES_URL.'/'.$createResponse->json('document_type.id');

        $this->withToken($this->hrToken)->putJson($typeUrl, ['name' => 'Payslip Copy'])->assertOk()->assertJsonPath('document_type.is_employee_visible', false);
        $this->withToken($this->hrToken)->putJson($typeUrl, ['name' => 'Payslip Copy', 'is_employee_visible' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors('is_employee_visible');
    }

    public function test_create_rejects_invalid_fields(): void
    {
        $invalidCases = [
            'missing name' => [[], 'name'],
            'long name' => [['name' => str_repeat('a', 151)], 'name'],
            'long description' => [['name' => 'Valid', 'description' => str_repeat('a', 1001)], 'description'],
        ];

        foreach ($invalidCases as [$invalidBody, $errorField]) {
            $this->withToken($this->hrToken)->postJson(self::DOCUMENT_TYPES_URL, $invalidBody)->assertUnprocessable()->assertJsonValidationErrors($errorField);
        }
    }

    public function test_duplicate_name_is_rejected_ignoring_case(): void
    {
        $this->withToken($this->hrToken)->postJson(self::DOCUMENT_TYPES_URL, ['name' => 'nbi CLEARANCE'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', StoreHrDocumentTypeRequest::NAME_TAKEN_MESSAGE);
    }

    public function test_update_keeps_its_own_name_and_rejects_another(): void
    {
        $documentType = HrDocumentType::factory()->create(['name' => 'Affidavit']);

        $this->withToken($this->hrToken)->putJson(self::DOCUMENT_TYPES_URL.'/'.$documentType->id, ['name' => 'affidavit', 'description' => 'Notarised'])
            ->assertOk()
            ->assertJsonPath('document_type.description', 'Notarised');
        $this->withToken($this->hrToken)->putJson(self::DOCUMENT_TYPES_URL.'/'.$documentType->id, ['name' => 'Memo'])->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_deactivate_and_reactivate_always_succeed(): void
    {
        $documentType = HrDocumentType::factory()->create();
        EmployeeDocument::factory()->create(['hr_document_type_id' => $documentType->id]);

        $this->withToken($this->hrToken)->putJson(self::DOCUMENT_TYPES_URL.'/'.$documentType->id.'/deactivate')->assertOk()->assertJsonPath('document_type.is_active', false);
        $this->withToken($this->hrToken)->putJson(self::DOCUMENT_TYPES_URL.'/'.$documentType->id.'/reactivate')->assertOk()->assertJsonPath('document_type.is_active', true);
    }

    public function test_unused_type_can_be_deleted(): void
    {
        $documentType = HrDocumentType::factory()->create();

        $this->withToken($this->hrToken)->deleteJson(self::DOCUMENT_TYPES_URL.'/'.$documentType->id)->assertNoContent();
        $this->assertModelMissing($documentType);
    }

    public function test_type_used_on_a_document_cannot_be_deleted(): void
    {
        $documentType = HrDocumentType::factory()->create();
        EmployeeDocument::factory()->create(['hr_document_type_id' => $documentType->id]);

        $this->withToken($this->hrToken)->deleteJson(self::DOCUMENT_TYPES_URL.'/'.$documentType->id)
            ->assertUnprocessable()
            ->assertExactJson(['message' => HrDocumentTypeController::USED_DELETE_MESSAGE]);
        $this->withToken($this->hrToken)->getJson(self::DOCUMENT_TYPES_URL.'/'.$documentType->id)->assertJsonPath('document_type.is_used', true);
    }

    public function test_missing_type_answers_404(): void
    {
        $missingUrl = self::DOCUMENT_TYPES_URL.'/'.self::MISSING_ID;

        $this->withToken($this->hrToken)->getJson($missingUrl)->assertNotFound();
        $this->withToken($this->hrToken)->putJson($missingUrl, ['name' => 'Valid'])->assertNotFound();
        $this->withToken($this->hrToken)->putJson($missingUrl.'/deactivate')->assertNotFound();
        $this->withToken($this->hrToken)->putJson($missingUrl.'/reactivate')->assertNotFound();
        $this->withToken($this->hrToken)->deleteJson($missingUrl)->assertNotFound();
    }
}
