<?php

namespace Tests\Feature;

use App\Models\RequirementType;
use App\Models\Student;
use App\Models\StudentRequirement;
use App\Models\StudentRequirementEvent;
use App\Support\StudentRequirementRecorder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use RuntimeException;
use Tests\Feature\Concerns\InteractsWithRequirements;
use Tests\TestCase;

class StudentRequirementFileTest extends TestCase
{
    use InteractsWithRequirements;
    use RefreshDatabase;

    private const PDF_MIME = 'application/pdf';

    private const MAX_KILOBYTES = 5120;

    private RequirementType $requirementType;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        $this->setUpFeeFixtures();
        $this->requirementType = $this->createType(self::BAPTISMAL);
        $this->student = Student::factory()->create();
    }

    public function test_upload_stores_file_privately_and_returns_metadata(): void
    {
        $uploadResponse = $this->uploadFile(UploadedFile::fake()->create('birth.pdf', 100, self::PDF_MIME))->assertOk();

        $storedPath = StudentRequirement::firstOrFail()->file_path;
        $this->assertStringStartsWith('requirements/'.$this->student->id.'/', $storedPath);
        Storage::disk('local')->assertExists($storedPath);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $fileSummary = $uploadResponse->json('requirement.file');
        $this->assertSame(['name', 'mime', 'size', 'uploaded_at'], array_keys($fileSummary));
        $this->assertSame('birth.pdf', $fileSummary['name']);
        $this->assertSame(self::PDF_MIME, $fileSummary['mime']);
        $this->assertSame(100 * 1024, $fileSummary['size']);
        $this->assertStringNotContainsString('file_path', $uploadResponse->getContent());
        $this->assertStringNotContainsString('requirements/', $uploadResponse->getContent());
        $uploadResponse->assertJsonPath('requirement.history.0.changed_fields', ['file'])->assertJsonPath('requirement.status', 'pending');
    }

    public function test_jpg_and_png_files_are_accepted(): void
    {
        $this->uploadFile(UploadedFile::fake()->create('photo.jpg', 10, 'image/jpeg'))->assertOk()->assertJsonPath('requirement.file.mime', 'image/jpeg');
        $this->uploadFile(UploadedFile::fake()->create('scan.png', 10, 'image/png'))->assertOk()->assertJsonPath('requirement.file.mime', 'image/png');
    }

    public function test_upload_rejects_other_types(): void
    {
        $rejectedFiles = [
            UploadedFile::fake()->create('shell.pdf', 10, 'text/x-php'),
            UploadedFile::fake()->create('notes.docx', 10, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
            UploadedFile::fake()->create('image.gif', 10, 'image/gif'),
            UploadedFile::fake()->create('script.php', 10, 'text/x-php'),
        ];

        foreach ($rejectedFiles as $rejectedFile) {
            $this->uploadFile($rejectedFile)->assertUnprocessable()->assertJsonValidationErrors(['file']);
        }

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('student_requirements', 0);
    }

    public function test_upload_accepts_exactly_5_mb_and_rejects_larger(): void
    {
        $this->uploadFile(UploadedFile::fake()->create('big.pdf', self::MAX_KILOBYTES + 1, self::PDF_MIME))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->uploadFile(UploadedFile::fake()->create('exact.pdf', self::MAX_KILOBYTES, self::PDF_MIME))->assertOk();
    }

    public function test_a_single_file_is_required(): void
    {
        $this->withToken($this->adminToken)->post($this->itemUrl($this->student, $this->requirementType, '/file'), [], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);
        $this->withToken($this->adminToken)->post($this->itemUrl($this->student, $this->requirementType, '/file'), ['file' => [UploadedFile::fake()->create('a.pdf', 1, self::PDF_MIME)]], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);
    }

    public function test_replacing_a_file_deletes_the_old_one_and_logs_history(): void
    {
        $this->uploadFile(UploadedFile::fake()->create('first.pdf', 10, self::PDF_MIME))->assertOk();
        $firstPath = StudentRequirement::firstOrFail()->file_path;

        $replaceResponse = $this->uploadFile(UploadedFile::fake()->create('second.pdf', 20, self::PDF_MIME))->assertOk();

        $secondPath = StudentRequirement::firstOrFail()->file_path;
        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('local')->assertMissing($firstPath);
        Storage::disk('local')->assertExists($secondPath);
        $replaceResponse->assertJsonPath('requirement.file.name', 'second.pdf')->assertJsonCount(2, 'requirement.history');
        $this->assertDatabaseCount('student_requirements', 1);
    }

    public function test_removing_a_file_clears_the_columns_and_logs_history(): void
    {
        $this->uploadFile(UploadedFile::fake()->create('birth.pdf', 10, self::PDF_MIME))->assertOk();
        $storedPath = StudentRequirement::firstOrFail()->file_path;

        $removeResponse = $this->withToken($this->adminToken)->deleteJson($this->itemUrl($this->student, $this->requirementType, '/file'))->assertOk();

        $removeResponse->assertJsonPath('requirement.file', null)->assertJsonCount(2, 'requirement.history')->assertJsonPath('requirement.history.0.changed_fields', ['file']);
        Storage::disk('local')->assertMissing($storedPath);
        $this->assertDatabaseHas('student_requirements', ['file_path' => null, 'file_name' => null, 'file_mime' => null, 'file_size' => null, 'file_uploaded_at' => null]);
    }

    public function test_removing_without_a_file_returns_404_with_the_message(): void
    {
        $this->withToken($this->adminToken)->deleteJson($this->itemUrl($this->student, $this->requirementType, '/file'))->assertNotFound()->assertExactJson(self::NO_FILE_BODY);
        $this->withToken($this->adminToken)->deleteJson(self::STUDENTS_URL.'/'.self::MISSING_ID.'/requirements/'.$this->requirementType->id.'/file')->assertNotFound()->assertExactJson(self::NO_FILE_BODY);
        $this->withToken($this->adminToken)->deleteJson($this->checklistUrl($this->student).'/'.self::MISSING_ID.'/file')->assertNotFound()->assertExactJson(self::NO_FILE_BODY);
    }

    public function test_download_returns_the_stored_bytes_with_headers(): void
    {
        $fileBytes = '%PDF-1.4 requirement scan';
        $this->uploadFile(UploadedFile::fake()->createWithContent('birth "copy".pdf', $fileBytes))->assertOk();

        $downloadResponse = $this->withToken($this->adminToken)->get($this->itemUrl($this->student, $this->requirementType, '/file'))->assertOk();

        $this->assertSame($fileBytes, $downloadResponse->streamedContent());
        $this->assertStringStartsWith(self::PDF_MIME, $downloadResponse->headers->get('Content-Type'));
        $this->assertSame('inline; filename="birth \"copy\".pdf"', $downloadResponse->headers->get('Content-Disposition'));
    }

    public function test_download_without_a_file_returns_404(): void
    {
        $this->withToken($this->adminToken)->getJson($this->itemUrl($this->student, $this->requirementType, '/file'))->assertNotFound()->assertExactJson(self::NO_FILE_BODY);

        StudentRequirement::factory()->create(['student_id' => $this->student->id, 'requirement_type_id' => $this->requirementType->id]);
        $this->withToken($this->adminToken)->getJson($this->itemUrl($this->student, $this->requirementType, '/file'))->assertNotFound()->assertExactJson(self::NO_FILE_BODY);
    }

    public function test_guest_gets_401_on_download(): void
    {
        $this->uploadFile(UploadedFile::fake()->create('birth.pdf', 10, self::PDF_MIME))->assertOk();

        // withToken keeps the header, and the guard keeps the first request's user, for the rest of the test
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        $this->getJson($this->itemUrl($this->student, $this->requirementType, '/file'))->assertUnauthorized()->assertExactJson(self::UNAUTHENTICATED_BODY);
    }

    public function test_upload_refuses_type_that_does_not_apply_and_stores_nothing(): void
    {
        $transfereeType = $this->createType(['code' => 'TRNS', 'applies_to' => 'transferee']);

        $this->withToken($this->adminToken)
            ->post($this->itemUrl($this->student, $transfereeType, '/file'), ['file' => UploadedFile::fake()->create('a.pdf', 10, self::PDF_MIME)], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertExactJson(self::NOT_APPLICABLE_BODY);

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('student_requirements', 0);
    }

    public function test_failed_save_removes_the_new_file(): void
    {
        $this->uploadFile(UploadedFile::fake()->create('first.pdf', 10, self::PDF_MIME))->assertOk();
        $firstPath = StudentRequirement::firstOrFail()->file_path;
        StudentRequirementEvent::creating(fn () => throw new RuntimeException('history write failed'));

        $this->uploadFile(UploadedFile::fake()->create('second.pdf', 10, self::PDF_MIME))->assertStatus(500);

        $this->assertSame([$firstPath], Storage::disk('local')->allFiles());
        $this->assertSame('first.pdf', StudentRequirement::firstOrFail()->file_name);
        $this->assertDatabaseCount('student_requirement_events', 1);
    }

    public function test_storage_failure_records_no_file(): void
    {
        // the local disk does not throw on a failed write, it returns false
        $failingDisk = Mockery::mock(FilesystemAdapter::class);
        $failingDisk->shouldReceive('putFileAs')->andReturn(false);
        Storage::set(StudentRequirementRecorder::FILE_DISK, $failingDisk);

        $this->uploadFile(UploadedFile::fake()->create('birth.pdf', 10, self::PDF_MIME))
            ->assertUnprocessable()
            ->assertJsonPath('message', StudentRequirementRecorder::FILE_SAVE_FAILED_MESSAGE)
            ->assertJsonPath('errors.file', [StudentRequirementRecorder::FILE_SAVE_FAILED_MESSAGE]);

        $this->assertDatabaseCount('student_requirements', 0);
        $this->assertDatabaseCount('student_requirement_events', 0);
    }

    private function uploadFile(UploadedFile $uploadedFile): TestResponse
    {
        return $this->withToken($this->adminToken)->post($this->itemUrl($this->student, $this->requirementType, '/file'), ['file' => $uploadedFile], ['Accept' => 'application/json']);
    }
}
