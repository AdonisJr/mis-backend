<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\EmployeeDocument;
use App\Models\HrDocumentType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteractsWithHr;
use Tests\TestCase;

class EmployeeDocumentTest extends TestCase
{
    use InteractsWithHr;
    use RefreshDatabase;

    private const JSON_HEADERS = ['Accept' => 'application/json'];

    private string $hrToken;

    private Employee $employee;

    private HrDocumentType $documentType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeHrDisk();
        $this->hrToken = $this->createHrToken();
        $this->employee = Employee::factory()->create();
        $this->documentType = HrDocumentType::factory()->create();
    }

    private function documentsUrl(): string
    {
        return self::HR_EMPLOYEES_URL.'/'.$this->employee->id.'/documents';
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function uploadDocument(array $overrides = []): TestResponse
    {
        return $this->withToken($this->hrToken)->post($this->documentsUrl(), [
            'hr_document_type_id' => $this->documentType->id,
            'file' => $this->makePdf(),
            ...$overrides,
        ], self::JSON_HEADERS);
    }

    public function test_upload_returns_201_stores_under_the_employee_folder_and_hides_the_path(): void
    {
        $uploadResponse = $this->uploadDocument(['issue_date' => '2026-01-10', 'expiry_date' => '2027-01-10', 'remarks' => 'Original copy'])
            ->assertCreated()
            ->assertJsonPath('document.employee_id', $this->employee->id)
            ->assertJsonPath('document.document_type', ['id' => $this->documentType->id, 'name' => $this->documentType->name])
            ->assertJsonPath('document.file_name', 'resume.pdf')
            ->assertJsonPath('document.file_mime', 'application/pdf')
            ->assertJsonPath('document.issue_date', '2026-01-10');

        $this->assertSame(self::DOCUMENT_KEYS, array_keys($uploadResponse->json('document')));
        $this->assertStringNotContainsString('file_path', $uploadResponse->getContent());
        $storedPath = EmployeeDocument::firstOrFail()->file_path;
        $this->assertStringStartsWith('hr/'.$this->employee->id.'/', $storedPath);
        Storage::disk(config('hr.disk'))->assertExists($storedPath);
        $this->assertSame(['documents'], EmployeeAuditLog::firstOrFail()->changed_fields);
    }

    public function test_upload_rejects_bad_files(): void
    {
        $badFiles = [
            'renamed exe' => UploadedFile::fake()->create('virus.pdf', 10, 'application/x-msdownload'),
            'exe extension' => UploadedFile::fake()->create('virus.exe', 10, 'application/pdf'),
            'oversized' => UploadedFile::fake()->create('big.pdf', 5121, 'application/pdf'),
            'missing' => null,
        ];

        foreach ($badFiles as $badFile) {
            $this->uploadDocument(['file' => $badFile])->assertUnprocessable()->assertJsonValidationErrors('file');
        }

        $this->uploadDocument(['hr_document_type_id' => HrDocumentType::factory()->inactive()->create()->id])->assertUnprocessable()->assertJsonValidationErrors('hr_document_type_id');
        $this->assertSame([], $this->findStoredFilePaths());
        $this->assertSame(0, EmployeeDocument::count());
        $this->uploadDocument(['file' => UploadedFile::fake()->create('limit.pdf', 5120, 'application/pdf')])->assertCreated();
    }

    public function test_issue_and_expiry_dates_may_be_equal_but_not_reversed(): void
    {
        $this->uploadDocument(['issue_date' => '2026-01-10', 'expiry_date' => '2026-01-10'])->assertCreated();
        $this->uploadDocument(['issue_date' => '2026-01-10', 'expiry_date' => '2026-01-09'])->assertUnprocessable()->assertJsonValidationErrors('expiry_date');
    }

    public function test_list_returns_all_documents_newest_first(): void
    {
        $olderDocument = EmployeeDocument::factory()->create(['employee_id' => $this->employee->id]);
        $olderDocument->forceFill(['created_at' => now()->subDay()])->save();
        $newerDocument = EmployeeDocument::factory()->create(['employee_id' => $this->employee->id]);
        EmployeeDocument::factory()->create();

        $this->withToken($this->hrToken)->getJson($this->documentsUrl())
            ->assertOk()
            ->assertJsonCount(2, 'documents')
            ->assertJsonPath('documents.0.id', $newerDocument->id)
            ->assertJsonPath('documents.1.id', $olderDocument->id);
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/documents')->assertNotFound();
    }

    public function test_update_without_a_file_keeps_the_stored_file(): void
    {
        $this->uploadDocument()->assertCreated();
        $document = EmployeeDocument::firstOrFail();
        $otherType = HrDocumentType::factory()->create();

        $this->withToken($this->hrToken)->post(self::DOCUMENTS_URL.'/'.$document->id, ['hr_document_type_id' => $otherType->id, 'remarks' => 'Updated'], self::JSON_HEADERS)
            ->assertOk()
            ->assertJsonPath('document.document_type.id', $otherType->id)
            ->assertJsonPath('document.remarks', 'Updated');
        $this->assertSame($document->file_path, $document->fresh()->file_path);
        Storage::disk(config('hr.disk'))->assertExists($document->file_path);
    }

    public function test_update_with_a_file_replaces_it_and_deletes_the_old_one(): void
    {
        $this->uploadDocument()->assertCreated();
        $document = EmployeeDocument::firstOrFail();
        $oldPath = $document->file_path;

        $this->withToken($this->hrToken)->post(self::DOCUMENTS_URL.'/'.$document->id, [
            'hr_document_type_id' => $this->documentType->id,
            'file' => $this->makePdf('replacement.pdf'),
        ], self::JSON_HEADERS)->assertOk()->assertJsonPath('document.file_name', 'replacement.pdf');

        $this->assertNotSame($oldPath, $document->fresh()->file_path);
        Storage::disk(config('hr.disk'))->assertMissing($oldPath);
        Storage::disk(config('hr.disk'))->assertExists($document->fresh()->file_path);
        $this->assertCount(1, $this->findStoredFilePaths());
    }

    public function test_delete_removes_the_row_and_the_file(): void
    {
        $this->uploadDocument()->assertCreated();
        $document = EmployeeDocument::firstOrFail();

        $this->withToken($this->hrToken)->deleteJson(self::DOCUMENTS_URL.'/'.$document->id)->assertNoContent();

        $this->assertModelMissing($document);
        Storage::disk(config('hr.disk'))->assertMissing($document->file_path);
        $this->withToken($this->hrToken)->deleteJson(self::DOCUMENTS_URL.'/'.self::MISSING_ID)->assertNotFound();
    }

    public function test_download_streams_the_file_inline_and_audits(): void
    {
        $this->uploadDocument()->assertCreated();
        $document = EmployeeDocument::firstOrFail();

        $downloadResponse = $this->withToken($this->hrToken)->get(self::DOCUMENTS_URL.'/'.$document->id.'/file')->assertOk();

        $this->assertStringStartsWith('application/pdf', $downloadResponse->headers->get('Content-Type'));
        $this->assertSame('inline; filename="resume.pdf"', $downloadResponse->headers->get('Content-Disposition'));
        $downloadRow = EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_DOCUMENT_DOWNLOAD)->firstOrFail();
        $this->assertSame(['employee_document:'.$document->id], $downloadRow->changed_fields);
    }

    public function test_download_of_missing_file_returns_404(): void
    {
        $document = EmployeeDocument::factory()->create(['employee_id' => $this->employee->id]);

        $this->withToken($this->hrToken)->getJson(self::DOCUMENTS_URL.'/'.$document->id.'/file')
            ->assertNotFound()
            ->assertExactJson(['message' => 'No file is attached to this record.']);
        $this->assertSame(0, EmployeeAuditLog::count());
        $this->withToken($this->hrToken)->getJson(self::DOCUMENTS_URL.'/'.self::MISSING_ID.'/file')->assertNotFound();
    }

    public function test_upload_to_a_missing_employee_answers_404_after_validation(): void
    {
        $missingUrl = self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/documents';

        $this->withToken($this->hrToken)->post($missingUrl, ['hr_document_type_id' => $this->documentType->id, 'file' => $this->makePdf()], self::JSON_HEADERS)->assertNotFound();
        $this->withToken($this->hrToken)->post($missingUrl, [], self::JSON_HEADERS)->assertUnprocessable();
        $this->assertSame([], $this->findStoredFilePaths());
    }
}
