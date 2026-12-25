<?php

namespace Tests\Feature;

use App\Models\Applicant;
use App\Models\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\InteractsWithRecruitment;
use Tests\TestCase;

class ApplicantCrudTest extends TestCase
{
    use InteractsWithRecruitment;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeHrDisk();
        $this->hrToken = $this->createHrToken();
    }

    private function applicantUrl(Applicant $applicant, string $suffix = ''): string
    {
        return self::APPLICANTS_URL.'/'.$applicant->id.$suffix;
    }

    public function test_create_with_a_resume_stores_it_under_the_applicant_folder_and_hides_the_path(): void
    {
        $createResponse = $this->uploadApplicantResume($this->hrToken)->assertCreated()
            ->assertJsonPath('applicant.last_name', self::APPLICANT_LAST_NAME)
            ->assertJsonPath('applicant.file_name', 'maria-resume.pdf')
            ->assertJsonPath('applicant.file_mime', 'application/pdf')
            ->assertJsonPath('applicant.purged_at', null)
            ->assertJsonPath('duplicate_warnings', []);
        $applicantId = $createResponse->json('applicant.id');

        $this->assertSame(self::APPLICANT_KEYS, array_keys($createResponse->json('applicant')));
        $this->assertStringNotContainsString('file_path', $createResponse->getContent());
        $storedPaths = $this->findStoredFilePaths();
        $this->assertCount(1, $storedPaths);
        $this->assertStringStartsWith('hr/applicants/'.$applicantId.'/', $storedPaths[0]);
        $this->assertSame($storedPaths[0], Applicant::findOrFail($applicantId)->file_path);
    }

    public function test_create_without_a_resume_keeps_the_file_columns_empty(): void
    {
        $this->postApplicant($this->hrToken)->assertCreated()->assertJsonPath('applicant.file_name', null)->assertJsonPath('applicant.file_size', null);

        $this->assertSame([], $this->findStoredFilePaths());
    }

    public function test_field_validation_rejects_missing_and_bad_values(): void
    {
        $badPayloads = [
            'last_name' => ['last_name' => null],
            'first_name' => ['first_name' => str_repeat('a', 101)],
            'email' => ['email' => 'not-an-email'],
            'source' => ['source' => 'billboard'],
            'contact' => ['contact' => str_repeat('1', 21)],
            'address' => ['address' => str_repeat('a', 501)],
        ];

        foreach ($badPayloads as $field => $override) {
            $this->postApplicant($this->hrToken, $override)->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $this->postApplicant($this->hrToken, ['email' => str_repeat('a', 142).'@mail.test'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertSame(0, Applicant::count());
    }

    public function test_resume_type_and_size_edges(): void
    {
        $rejectedFiles = [
            'renamed exe' => UploadedFile::fake()->create('virus.pdf', 10, 'application/x-msdownload'),
            'exe extension' => UploadedFile::fake()->create('virus.exe', 10, 'application/pdf'),
            'oversized' => UploadedFile::fake()->create('big.pdf', 5121, 'application/pdf'),
        ];

        foreach ($rejectedFiles as $label => $rejectedFile) {
            $this->postApplicant($this->hrToken, [], $rejectedFile)->assertUnprocessable()->assertJsonValidationErrors('resume');
        }

        $this->postApplicant($this->hrToken, [], UploadedFile::fake()->create('limit.pdf', 5120, 'application/pdf'))->assertCreated();
        $this->assertSame(1, Applicant::count());
    }

    public function test_birth_date_today_is_refused_and_yesterday_is_accepted(): void
    {
        $this->postApplicant($this->hrToken, ['birth_date' => today()->toDateString()])->assertUnprocessable()->assertJsonValidationErrors('birth_date');
        $this->postApplicant($this->hrToken, ['birth_date' => today()->subDay()->toDateString()])->assertCreated();
    }

    public function test_update_replaces_the_resume_and_deletes_the_old_file_while_an_absent_resume_keeps_it(): void
    {
        $applicantId = $this->uploadApplicantResume($this->hrToken)->json('applicant.id');
        $oldPath = Applicant::findOrFail($applicantId)->file_path;
        $applicant = Applicant::findOrFail($applicantId);

        $this->withToken($this->hrToken)->post($this->applicantUrl($applicant), $this->buildApplicantPayload(['first_name' => 'Marie']), self::JSON_HEADERS)
            ->assertOk()->assertJsonPath('applicant.first_name', 'Marie')->assertJsonPath('applicant.file_name', 'maria-resume.pdf');
        $this->assertSame([$oldPath], $this->findStoredFilePaths());

        $this->withToken($this->hrToken)->post($this->applicantUrl($applicant), [...$this->buildApplicantPayload(), 'resume' => $this->makePdf('newer.pdf')], self::JSON_HEADERS)
            ->assertOk()->assertJsonPath('applicant.file_name', 'newer.pdf');

        $newPath = $applicant->fresh()->file_path;
        $this->assertNotSame($oldPath, $newPath);
        $this->assertSame([$newPath], $this->findStoredFilePaths());
    }

    public function test_update_of_a_purged_applicant_is_refused_and_leaves_no_file(): void
    {
        $purgedApplicant = Applicant::factory()->purged()->create();

        $this->withToken($this->hrToken)->post($this->applicantUrl($purgedApplicant), [...$this->buildApplicantPayload(), 'resume' => $this->makePdf()], self::JSON_HEADERS)
            ->assertUnprocessable()->assertJsonPath('errors.applicant.0', Applicant::PURGED_MESSAGE);

        $this->assertNull($purgedApplicant->fresh()->last_name);
        $this->assertSame([], $this->findStoredFilePaths());
    }

    public function test_list_hides_purged_applicants_and_searches_by_name_and_email(): void
    {
        Applicant::factory()->create(['last_name' => 'Zamora', 'first_name' => 'Ana', 'email' => 'ana.z@example.test', 'source' => 'referral']);
        Applicant::factory()->create(['last_name' => 'Abad', 'first_name' => 'Ben', 'email' => 'ben@example.test']);
        Applicant::factory()->purged()->create();

        $listResponse = $this->withToken($this->hrToken)->getJson(self::APPLICANTS_URL)->assertOk()
            ->assertJsonCount(2, 'applicants')->assertJsonPath('applicants.0.last_name', 'Abad')
            ->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 2]);
        $this->assertSame(self::APPLICANT_KEYS, array_keys($listResponse->json('applicants.0')));

        $this->withToken($this->hrToken)->getJson(self::APPLICANTS_URL.'?search=ZAMORA')->assertOk()->assertJsonCount(1, 'applicants');
        $this->withToken($this->hrToken)->getJson(self::APPLICANTS_URL.'?search=ben@example')->assertOk()->assertJsonCount(1, 'applicants');
        $this->withToken($this->hrToken)->getJson(self::APPLICANTS_URL.'?source=referral')->assertOk()->assertJsonCount(1, 'applicants');
        $this->withToken($this->hrToken)->getJson(self::APPLICANTS_URL.'?source=bogus')->assertUnprocessable()->assertJsonValidationErrors('source');
    }

    public function test_show_returns_the_applicant_including_a_purged_one_and_404_for_an_unknown_id(): void
    {
        $purgedApplicant = Applicant::factory()->purged()->create();
        $applicant = Applicant::factory()->create();

        $this->withToken($this->hrToken)->getJson($this->applicantUrl($applicant))->assertOk()->assertJsonPath('applicant.id', $applicant->id);
        $this->withToken($this->hrToken)->getJson($this->applicantUrl($purgedApplicant))->assertOk()->assertJsonPath('applicant.last_name', null)->assertJsonPath('applicant.purged_at', fn ($purgedAt) => $purgedAt !== null);
        $this->withToken($this->hrToken)->getJson(self::APPLICANTS_URL.'/999999')->assertNotFound();
        $this->withToken($this->hrToken)->post(self::APPLICANTS_URL.'/999999', $this->buildApplicantPayload(), self::JSON_HEADERS)->assertNotFound();
        $this->withToken($this->hrToken)->post(self::APPLICANTS_URL.'/999999', [], self::JSON_HEADERS)->assertUnprocessable();
    }

    public function test_delete_returns_204_and_removes_the_file(): void
    {
        $applicantId = $this->uploadApplicantResume($this->hrToken)->json('applicant.id');

        $this->withToken($this->hrToken)->deleteJson(self::APPLICANTS_URL.'/'.$applicantId)->assertNoContent();

        $this->assertDatabaseMissing('applicants', ['id' => $applicantId]);
        $this->assertSame([], $this->findStoredFilePaths());
    }

    public function test_delete_with_applications_is_refused_and_keeps_the_file(): void
    {
        $applicantId = $this->uploadApplicantResume($this->hrToken)->json('applicant.id');
        Application::factory()->create(['applicant_id' => $applicantId]);

        $this->withToken($this->hrToken)->deleteJson(self::APPLICANTS_URL.'/'.$applicantId)
            ->assertUnprocessable()->assertJsonPath('errors.applicant.0', Applicant::HAS_APPLICATIONS_MESSAGE);

        $this->assertDatabaseHas('applicants', ['id' => $applicantId]);
        $this->assertCount(1, Storage::disk(config('hr.disk'))->allFiles());
    }
}
