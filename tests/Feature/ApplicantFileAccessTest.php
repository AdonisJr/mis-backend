<?php

namespace Tests\Feature;

use App\Models\Applicant;
use App\Models\ApplicantAccessLog;
use App\Models\Application;
use App\Models\EmployeeAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\InteractsWithRecruitment;
use Tests\TestCase;

class ApplicantFileAccessTest extends TestCase
{
    use InteractsWithRecruitment;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeHrDisk();
    }

    private function resumeUrl(int $applicantId): string
    {
        return self::APPLICANTS_URL.'/'.$applicantId.'/resume';
    }

    private function switchUser(User $user): string
    {
        $this->app->make('auth')->forgetGuards();

        return $this->createTokenFor($user);
    }

    public function test_hr_streams_the_resume_inline_and_an_access_log_row_is_written(): void
    {
        $hrToken = $this->createHrToken();
        $applicantId = $this->uploadApplicantResume($hrToken)->json('applicant.id');

        $downloadResponse = $this->withToken($hrToken)->get($this->resumeUrl($applicantId), self::JSON_HEADERS)->assertOk();

        $this->assertStringStartsWith('inline; filename="maria-resume.pdf"', $downloadResponse->headers->get('Content-Disposition'));
        $accessLog = ApplicantAccessLog::sole();
        $this->assertSame([$applicantId, User::where('email', 'hr@school.test')->value('id'), ApplicantAccessLog::ACTION_RESUME_DOWNLOAD, '127.0.0.1'], [
            $accessLog->applicant_id, $accessLog->actor_user_id, $accessLog->action, $accessLog->ip_address,
        ]);
    }

    public function test_admin_downloads_and_a_missing_file_answers_404_without_a_log(): void
    {
        $hrToken = $this->createHrToken();
        $applicantId = $this->uploadApplicantResume($hrToken)->json('applicant.id');
        $adminToken = $this->switchUser(User::factory()->admin()->create(['email' => 'acting@admin.test']));
        $withoutFile = Applicant::factory()->create();
        $fileGone = Applicant::factory()->create(['file_path' => 'hr/applicants/9/gone.pdf', 'file_name' => 'gone.pdf', 'file_mime' => 'application/pdf', 'file_size' => 5]);

        $this->withToken($adminToken)->get($this->resumeUrl($applicantId), self::JSON_HEADERS)->assertOk();
        $this->assertSame(1, ApplicantAccessLog::count());

        foreach ([$withoutFile, $fileGone] as $applicant) {
            $this->withToken($adminToken)->getJson($this->resumeUrl($applicant->id))->assertNotFound()->assertExactJson(['message' => 'No file is attached to this record.']);
        }

        $this->withToken($adminToken)->getJson($this->resumeUrl(999999))->assertNotFound();
        $this->assertSame(1, ApplicantAccessLog::count());
    }

    public function test_staff_roles_get_403_on_the_download_and_the_upload(): void
    {
        $applicantId = $this->uploadApplicantResume($this->createHrToken())->json('applicant.id');

        foreach (['registrar', 'cashier', 'accountant', 'employee', 'teacher'] as $roleState) {
            $roleToken = $this->switchUser(User::factory()->{$roleState}()->create(['email' => $roleState.'@school.test']));

            $this->withToken($roleToken)->getJson($this->resumeUrl($applicantId))->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
            $this->postApplicant($roleToken, [], $this->makePdf())->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
        }

        $this->assertSame(0, ApplicantAccessLog::count());
        $this->assertSame(1, Applicant::count());
    }

    public function test_student_and_parent_get_403_and_a_guest_gets_401(): void
    {
        $applicantId = $this->uploadApplicantResume($this->createHrToken())->json('applicant.id');

        foreach (['studentAccount', 'parentAccount'] as $accountState) {
            $accountToken = $this->switchUser(User::factory()->{$accountState}()->create());
            $this->withToken($accountToken)->getJson($this->resumeUrl($applicantId))->assertForbidden();
            $this->postApplicant($accountToken, [], $this->makePdf())->assertForbidden();
        }

        $this->app->make('auth')->forgetGuards();
        $this->flushHeaders();
        $this->getJson($this->resumeUrl($applicantId))->assertUnauthorized();
        $this->postJson(self::APPLICANTS_URL, $this->buildApplicantPayload())->assertUnauthorized();
        $this->assertSame(0, ApplicantAccessLog::count());
    }

    public function test_the_copied_201_resume_downloads_through_the_document_route_with_the_document_audit_row(): void
    {
        $hrToken = $this->createHrToken();
        $applicantId = $this->uploadApplicantResume($hrToken)->json('applicant.id');
        $application = Application::factory()->atStage('offer')->create(['applicant_id' => $applicantId]);
        $employeeId = $this->withToken($hrToken)->postJson($this->hireUrl($application), $this->buildHirePayload())->assertCreated()->json('employee.id');
        $documentId = $this->withToken($hrToken)->getJson(self::HR_EMPLOYEES_URL.'/'.$employeeId.'/documents')->assertOk()->assertJsonPath('documents.0.document_type.name', 'Resume')->json('documents.0.id');

        $this->withToken($hrToken)->get(self::DOCUMENTS_URL.'/'.$documentId.'/file', self::JSON_HEADERS)->assertOk();

        $auditLog = EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_DOCUMENT_DOWNLOAD)->sole();
        $this->assertSame([$employeeId, ['employee_document:'.$documentId]], [$auditLog->employee_id, $auditLog->changed_fields]);
        $this->assertSame(0, ApplicantAccessLog::count());
    }

    public function test_resumes_are_stored_on_the_configured_hr_disk_only(): void
    {
        config(['hr.disk' => 'recruitment_private']);
        Storage::fake('recruitment_private');
        Storage::fake('local');
        Storage::fake('public');

        $applicantId = $this->uploadApplicantResume($this->createHrToken())->json('applicant.id');

        $this->assertCount(1, Storage::disk('recruitment_private')->allFiles());
        $this->assertStringStartsWith('hr/applicants/'.$applicantId.'/', Storage::disk('recruitment_private')->allFiles()[0]);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
