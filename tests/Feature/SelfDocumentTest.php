<?php

namespace Tests\Feature;

use App\Models\EmployeeAuditLog;
use App\Models\EmployeeDocument;
use App\Models\HrDocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithSelfService;
use Tests\TestCase;

class SelfDocumentTest extends TestCase
{
    use InteractsWithSelfService;
    use RefreshDatabase;

    private User $employeeUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->fakeHrDisk();
        $this->employeeUser = $this->createSelfServiceUser();
    }

    private function uploadFor(User $owner, HrDocumentType $documentType): EmployeeDocument
    {
        $this->actAsHr()->post(self::HR_EMPLOYEES_URL.'/'.$owner->employee->id.'/documents', [
            'hr_document_type_id' => $documentType->id,
            'file' => $this->makePdf(),
        ], ['Accept' => 'application/json'])->assertCreated();

        return EmployeeDocument::where('employee_id', $owner->employee->id)->where('hr_document_type_id', $documentType->id)->latest('id')->firstOrFail();
    }

    public function test_lists_only_own_documents_of_visible_types(): void
    {
        $visibleType = HrDocumentType::factory()->employeeVisible()->create();
        $hiddenType = HrDocumentType::factory()->create();
        $visibleDocument = $this->uploadFor($this->employeeUser, $visibleType);
        $this->uploadFor($this->employeeUser, $hiddenType);
        $this->uploadFor($this->createSelfServiceUser(), $visibleType);

        $listResponse = $this->actAsUser($this->employeeUser)->getJson(self::ME_URL.'/documents')->assertOk();

        $this->assertSame([$visibleDocument->id], $listResponse->json('documents.*.id'));
        $this->assertSame(self::DOCUMENT_KEYS, array_keys($listResponse->json('documents.0')));
    }

    public function test_download_streams_the_file_and_audits(): void
    {
        $visibleDocument = $this->uploadFor($this->employeeUser, HrDocumentType::factory()->employeeVisible()->create());

        $downloadResponse = $this->actAsUser($this->employeeUser)->get(self::ME_URL.'/documents/'.$visibleDocument->id.'/file')->assertOk();

        $this->assertStringStartsWith('application/pdf', $downloadResponse->headers->get('Content-Type'));
        $auditRow = EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_DOCUMENT_DOWNLOAD)->firstOrFail();
        $this->assertSame(['employee_document:'.$visibleDocument->id], $auditRow->changed_fields);
        $this->assertSame($this->employeeUser->employee->id, $auditRow->employee_id);
    }

    public function test_a_document_of_a_hidden_type_is_404(): void
    {
        $hiddenDocument = $this->uploadFor($this->employeeUser, HrDocumentType::factory()->create());

        $this->actAsUser($this->employeeUser)->getJson(self::ME_URL.'/documents/'.$hiddenDocument->id.'/file')->assertNotFound();
        $this->assertSame(0, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_DOCUMENT_DOWNLOAD)->count());
    }

    public function test_another_employees_document_is_404(): void
    {
        $otherDocument = $this->uploadFor($this->createSelfServiceUser(), HrDocumentType::factory()->employeeVisible()->create());

        $this->actAsUser($this->employeeUser)->getJson(self::ME_URL.'/documents/'.$otherDocument->id.'/file')->assertNotFound();
        $this->assertSame(0, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_DOCUMENT_DOWNLOAD)->count());
    }
}
