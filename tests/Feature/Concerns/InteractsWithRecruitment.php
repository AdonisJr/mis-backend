<?php

namespace Tests\Feature\Concerns;

use App\Models\Applicant;
use App\Models\Application;
use App\Models\Employee;
use App\Models\JobOpening;
use App\Models\Position;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

trait InteractsWithRecruitment
{
    use InteractsWithHr;

    private const JSON_HEADERS = ['Accept' => 'application/json'];

    private const JOB_OPENINGS_URL = self::HR_URL.'/job-openings';

    private const APPLICANTS_URL = self::HR_URL.'/applicants';

    private const APPLICATIONS_URL = self::HR_URL.'/applications';

    private const INTERVIEWS_URL = self::HR_URL.'/interviews';

    private const ONBOARDING_TEMPLATES_URL = self::HR_URL.'/onboarding-templates';

    private const ONBOARDING_CHECKLISTS_URL = self::HR_URL.'/onboarding-checklists';

    private const CHECKLIST_ITEMS_URL = self::HR_URL.'/onboarding-checklist-items';

    private const APPLICANT_LAST_NAME = 'Santos';

    private const APPLICANT_FIRST_NAME = 'Maria';

    private const APPLICANT_EMAIL = 'maria.santos@example.test';

    private const APPLICANT_BIRTH_DATE = '1995-03-14';

    private const HIRE_DATE = '2090-03-01';

    private const OPENING_KEYS = ['id', 'position', 'department', 'slots', 'employment_type', 'description', 'qualifications', 'requires_demo_teaching', 'status', 'opened_on', 'closed_on', 'application_count', 'created_at', 'updated_at'];

    private const APPLICANT_KEYS = ['id', 'last_name', 'first_name', 'middle_name', 'birth_date', 'contact', 'email', 'address', 'source', 'file_name', 'file_mime', 'file_size', 'purged_at', 'created_at', 'updated_at'];

    private const WARNING_KEYS = ['id', 'last_name', 'first_name', 'email', 'birth_date', 'matched_on'];

    private const APPLICATION_KEYS = ['id', 'job_opening', 'applicant', 'stage', 'allowed_stages', 'hired_employee', 'stage_events', 'created_at', 'updated_at'];

    private const BOARD_ROW_KEYS = ['id', 'applicant', 'stage', 'allowed_stages', 'hired_employee', 'created_at', 'updated_at'];

    private const STAGE_EVENT_KEYS = ['id', 'from_stage', 'to_stage', 'note', 'actor', 'created_at'];

    private const INTERVIEW_KEYS = ['id', 'application_id', 'scheduled_at', 'interviewers', 'notes', 'rating', 'recommendation', 'created_at', 'updated_at'];

    private const TEMPLATE_KEYS = ['id', 'name', 'is_default', 'items', 'created_at', 'updated_at'];

    private const TEMPLATE_ITEM_KEYS = ['id', 'label', 'kind', 'document_type', 'sort_order'];

    private const CHECKLIST_KEYS = ['id', 'employee_id', 'template_name', 'pending_count', 'items', 'created_at', 'updated_at'];

    private const CHECKLIST_ITEM_KEYS = ['id', 'label', 'kind', 'document_type', 'sort_order', 'is_done', 'done_on', 'done_by'];

    private const CHECKLIST_ROW_KEYS = ['id', 'employee', 'template_name', 'item_count', 'pending_count', 'created_at'];

    private const RECRUITMENT_ROUTES = [
        'GET job-openings', 'POST job-openings', 'GET job-openings/{id}', 'PUT job-openings/{id}', 'PUT job-openings/{id}/status', 'DELETE job-openings/{id}',
        'GET job-openings/{id}/applications', 'GET applicants', 'POST applicants', 'GET applicants/{id}', 'POST applicants/{id}', 'DELETE applicants/{id}',
        'GET applicants/{id}/resume', 'GET applicants/{id}/applications', 'POST applicants/{id}/applications', 'PUT applications/{id}/stage',
        'POST applications/{id}/hire', 'GET applications/{id}/interviews', 'POST applications/{id}/interviews', 'PUT interviews/{id}', 'DELETE interviews/{id}',
        'GET onboarding-templates', 'POST onboarding-templates', 'PUT onboarding-templates/{id}', 'PUT onboarding-templates/{id}/default',
        'DELETE onboarding-templates/{id}', 'GET onboarding-checklists', 'GET employees/{id}/onboarding-checklist', 'POST employees/{id}/onboarding-checklist',
        'PUT onboarding-checklist-items/{id}',
    ];

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildOpeningPayload(array $overrides = []): array
    {
        return [
            'position_id' => Position::factory()->create()->id,
            'department_id' => null,
            'slots' => 2,
            'employment_type' => 'regular',
            'description' => 'Teach grade 5 science',
            'qualifications' => 'LET passer',
            'requires_demo_teaching' => false,
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildApplicantPayload(array $overrides = []): array
    {
        return [
            'last_name' => self::APPLICANT_LAST_NAME,
            'first_name' => self::APPLICANT_FIRST_NAME,
            'middle_name' => 'Reyes',
            'birth_date' => self::APPLICANT_BIRTH_DATE,
            'contact' => '09171234567',
            'email' => self::APPLICANT_EMAIL,
            'address' => '5 Mabini Street',
            'source' => 'referral',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function postApplicant(string $token, array $overrides = [], ?UploadedFile $resume = null): TestResponse
    {
        $payload = $this->buildApplicantPayload($overrides);

        return $this->withToken($token)->post(self::APPLICANTS_URL, $resume === null ? $payload : [...$payload, 'resume' => $resume], self::JSON_HEADERS);
    }

    private function uploadApplicantResume(string $token): TestResponse
    {
        return $this->postApplicant($token, [], $this->makePdf('maria-resume.pdf', 20));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildHirePayload(array $overrides = []): array
    {
        return [
            'hire_date' => self::HIRE_DATE,
            'position_id' => Position::factory()->create()->id,
            'employment_type' => 'probationary',
            'pay_basis' => 'monthly',
            'rate' => '25000.50',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $applicantState
     */
    private function createOfferApplication(?JobOpening $opening = null, array $applicantState = []): Application
    {
        $applicant = Applicant::factory()->create([
            'last_name' => self::APPLICANT_LAST_NAME,
            'first_name' => self::APPLICANT_FIRST_NAME,
            'middle_name' => 'Reyes',
            'birth_date' => self::APPLICANT_BIRTH_DATE,
            'contact' => '09171234567',
            'address' => '5 Mabini Street',
            ...$applicantState,
        ]);

        return Application::factory()->atStage(Application::STAGE_OFFER)->create([
            'applicant_id' => $applicant->id,
            'job_opening_id' => ($opening ?? JobOpening::factory()->create())->id,
        ]);
    }

    private function hireUrl(Application $application): string
    {
        return self::APPLICATIONS_URL.'/'.$application->id.'/hire';
    }

    private function countEmployees(): int
    {
        return Employee::count();
    }

    private function countQueriesWithoutTokens(): int
    {
        // Sanctum writes the token's last_used_at only on the first request, so token queries are left out of the comparison
        return collect(DB::getQueryLog())->reject(fn (array $loggedQuery) => str_contains($loggedQuery['query'], 'personal_access_tokens'))->count();
    }
}
