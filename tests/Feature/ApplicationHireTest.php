<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\EmployeeOnboardingChecklist;
use App\Models\HrDocumentType;
use App\Models\JobOpening;
use App\Models\OnboardingChecklistTemplate;
use App\Models\OnboardingChecklistTemplateItem;
use App\Models\PaySchedule;
use App\Models\Position;
use App\Support\ApplicantHirer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\InteractsWithRecruitment;
use Tests\TestCase;

class ApplicationHireTest extends TestCase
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

    public function test_a_hire_creates_exactly_one_employee_pre_filled_from_the_applicant_and_the_hire_form(): void
    {
        $department = Department::factory()->create();
        $position = Position::factory()->create();
        $application = $this->createOfferApplication(JobOpening::factory()->create(['position_id' => $position->id]), ['email' => self::APPLICANT_EMAIL]);

        $hireResponse = $this->withToken($this->hrToken)->postJson($this->hireUrl($application), $this->buildHirePayload(['position_id' => $position->id, 'department_id' => $department->id]))
            ->assertCreated()
            ->assertJsonPath('employee.employee_no', 'EMP-0001')
            ->assertJsonPath('employee.last_name', self::APPLICANT_LAST_NAME)
            ->assertJsonPath('application.stage', 'hired');

        $this->assertSame(['id', 'employee_no', 'last_name', 'first_name'], array_keys($hireResponse->json('employee')));
        $this->assertSame(self::APPLICATION_KEYS, array_keys($hireResponse->json('application')));
        $this->assertSame(1, $this->countEmployees());
        $employee = Employee::findOrFail($hireResponse->json('employee.id'));
        $this->assertSame([self::APPLICANT_FIRST_NAME, 'Reyes', self::APPLICANT_BIRTH_DATE, '5 Mabini Street', '09171234567', self::APPLICANT_EMAIL], [
            $employee->first_name, $employee->middle_name, $employee->birth_date->toDateString(), $employee->address, $employee->contact, $employee->personal_email,
        ]);
        $this->assertSame([$department->id, $position->id, 'probationary', self::HIRE_DATE, 'monthly', Employee::STATUS_ACTIVE], [
            $employee->department_id, $employee->position_id, $employee->employment_type, $employee->hire_date->toDateString(), $employee->pay_basis, $employee->employment_status,
        ]);
        $this->assertNull($employee->sex);
    }

    public function test_a_hire_records_the_hire_date_rate_change_the_audit_rows_and_the_default_schedules(): void
    {
        $application = $this->createOfferApplication();

        $employeeId = $this->withToken($this->hrToken)->postJson($this->hireUrl($application), $this->buildHirePayload())->assertCreated()->json('employee.id');
        $employee = Employee::findOrFail($employeeId);

        $rateChange = $employee->rateChanges()->sole();
        $this->assertSame(['monthly', '25000.50', self::HIRE_DATE, Application::HIRE_RATE_REASON], [$rateChange->pay_basis, $rateChange->rate, $rateChange->effective_date->toDateString(), $rateChange->reason]);
        $this->assertNotNull($rateChange->recorded_by_user_id);
        $this->assertSame(EmployeeAuditLog::where('employee_id', $employeeId)->orderBy('id')->pluck('action')->all(), [EmployeeAuditLog::ACTION_CREATE, EmployeeAuditLog::ACTION_RATE_CHANGE]);
        $this->assertSame(['rate'], EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_RATE_CHANGE)->sole()->changed_fields);
        $this->assertSame(PaySchedule::findDefault() === null ? 0 : 1, $employee->payScheduleAssignments()->count());
    }

    public function test_a_hire_marks_the_application_hired_with_an_event_and_the_employee_link(): void
    {
        $application = $this->createOfferApplication();

        $hireResponse = $this->withToken($this->hrToken)->postJson($this->hireUrl($application), $this->buildHirePayload())->assertCreated()
            ->assertJsonPath('application.allowed_stages', [])
            ->assertJsonPath('application.stage_events.0.from_stage', 'offer')
            ->assertJsonPath('application.stage_events.0.to_stage', 'hired');

        $this->assertSame($hireResponse->json('employee.id'), $application->fresh()->hired_employee_id);
        $this->assertSame(['id' => $hireResponse->json('employee.id'), 'employee_no' => 'EMP-0001'], $hireResponse->json('application.hired_employee'));
    }

    public function test_a_repeat_submit_and_an_application_not_at_the_offer_stage_are_refused(): void
    {
        $application = $this->createOfferApplication();
        $this->withToken($this->hrToken)->postJson($this->hireUrl($application), $this->buildHirePayload())->assertCreated();

        $this->withToken($this->hrToken)->postJson($this->hireUrl($application), $this->buildHirePayload())
            ->assertUnprocessable()->assertJsonPath('errors.application.0', Application::NOT_AT_OFFER_MESSAGE);
        $this->assertSame(1, $this->countEmployees());

        $screeningApplication = Application::factory()->atStage('screening')->create();
        $this->withToken($this->hrToken)->postJson($this->hireUrl($screeningApplication), $this->buildHirePayload())
            ->assertUnprocessable()->assertJsonPath('errors.application.0', Application::NOT_AT_OFFER_MESSAGE);
        $this->assertSame(1, $this->countEmployees());
    }

    public function test_an_applicant_already_hired_through_another_application_is_refused(): void
    {
        $firstApplication = $this->createOfferApplication();
        $this->withToken($this->hrToken)->postJson($this->hireUrl($firstApplication), $this->buildHirePayload())->assertCreated();
        $secondApplication = Application::factory()->atStage('offer')->create(['applicant_id' => $firstApplication->applicant_id]);

        $this->withToken($this->hrToken)->postJson($this->hireUrl($secondApplication), $this->buildHirePayload())
            ->assertUnprocessable()->assertJsonPath('errors.application.0', Application::APPLICANT_HIRED_MESSAGE);

        $this->assertSame(1, $this->countEmployees());
        $this->assertSame('offer', $secondApplication->fresh()->stage);
    }

    public function test_the_resume_is_copied_into_the_201_file_as_a_resume_document_and_the_applicant_keeps_its_file(): void
    {
        $applicantId = $this->uploadApplicantResume($this->hrToken)->json('applicant.id');
        $application = Application::factory()->atStage('offer')->create(['applicant_id' => $applicantId]);
        $applicantPath = $application->applicant->file_path;

        $employeeId = $this->withToken($this->hrToken)->postJson($this->hireUrl($application), $this->buildHirePayload())->assertCreated()->json('employee.id');

        $document = Employee::findOrFail($employeeId)->documents()->sole();
        $this->assertSame(HrDocumentType::RESUME_NAME, $document->documentType->name);
        $this->assertSame([ApplicantHirer::RESUME_REMARKS, 'maria-resume.pdf', 'application/pdf'], [$document->remarks, $document->file_name, $document->file_mime]);
        $this->assertStringStartsWith('hr/'.$employeeId.'/', $document->file_path);
        $this->assertEqualsCanonicalizing([$applicantPath, $document->file_path], $this->findStoredFilePaths());
        $this->assertContains(['update', ['documents']], EmployeeAuditLog::where('employee_id', $employeeId)->get()->map(fn ($auditLog) => [$auditLog->action, $auditLog->changed_fields])->all());
    }

    public function test_an_applicant_without_a_resume_or_optional_fields_becomes_a_clean_employee_with_no_document(): void
    {
        $application = $this->createOfferApplication(null, ['middle_name' => null, 'birth_date' => null, 'contact' => null, 'address' => null, 'email' => null]);

        $employeeId = $this->withToken($this->hrToken)->postJson($this->hireUrl($application), $this->buildHirePayload())->assertCreated()->json('employee.id');

        $employee = Employee::findOrFail($employeeId);
        $this->assertSame([null, null, null, null, null, null], [$employee->middle_name, $employee->birth_date, $employee->contact, $employee->address, $employee->personal_email, $employee->department_id]);
        $this->assertSame(0, $employee->documents()->count());
        $this->assertSame([], $this->findStoredFilePaths());
    }

    public function test_the_checklist_comes_from_the_default_template_when_the_key_is_absent_and_from_the_picked_template_otherwise(): void
    {
        $defaultTemplate = OnboardingChecklistTemplate::factory()->asDefault()->create(['name' => 'New hire']);
        OnboardingChecklistTemplateItem::factory()->create(['template_id' => $defaultTemplate->id, 'label' => 'Sign contract', 'kind' => 'contract', 'sort_order' => 1]);
        $pickedTemplate = OnboardingChecklistTemplate::factory()->create(['name' => 'Teacher']);
        OnboardingChecklistTemplateItem::factory()->count(2)->create(['template_id' => $pickedTemplate->id]);

        $defaultEmployeeId = $this->withToken($this->hrToken)->postJson($this->hireUrl($this->createOfferApplication()), $this->buildHirePayload())->assertCreated()->json('employee.id');
        $pickedEmployeeId = $this->withToken($this->hrToken)->postJson($this->hireUrl($this->createOfferApplication()), $this->buildHirePayload(['onboarding_template_id' => $pickedTemplate->id]))->assertCreated()->json('employee.id');

        $defaultChecklist = EmployeeOnboardingChecklist::where('employee_id', $defaultEmployeeId)->sole();
        $this->assertSame(['New hire', $defaultTemplate->id, 1], [$defaultChecklist->template_name, $defaultChecklist->template_id, $defaultChecklist->items()->count()]);
        $pickedChecklist = EmployeeOnboardingChecklist::where('employee_id', $pickedEmployeeId)->sole();
        $this->assertSame(['Teacher', 2], [$pickedChecklist->template_name, $pickedChecklist->items()->count()]);
    }

    public function test_no_checklist_is_built_without_a_default_and_when_the_template_key_is_null(): void
    {
        $noDefaultEmployeeId = $this->withToken($this->hrToken)->postJson($this->hireUrl($this->createOfferApplication()), $this->buildHirePayload())->assertCreated()->json('employee.id');

        $defaultTemplate = OnboardingChecklistTemplate::factory()->asDefault()->create();
        OnboardingChecklistTemplateItem::factory()->create(['template_id' => $defaultTemplate->id]);
        $nullEmployeeId = $this->withToken($this->hrToken)->postJson($this->hireUrl($this->createOfferApplication()), $this->buildHirePayload(['onboarding_template_id' => null]))->assertCreated()->json('employee.id');

        $this->assertSame(0, EmployeeOnboardingChecklist::whereIn('employee_id', [$noDefaultEmployeeId, $nullEmployeeId])->count());
    }

    public function test_the_openings_own_inactive_position_is_accepted_but_another_inactive_position_is_not(): void
    {
        $openingPosition = Position::factory()->create();
        $application = $this->createOfferApplication(JobOpening::factory()->create(['position_id' => $openingPosition->id]));
        $openingPosition->forceFill(['is_active' => false])->save();
        $otherInactive = Position::factory()->inactive()->create();

        $this->withToken($this->hrToken)->postJson($this->hireUrl($application), $this->buildHirePayload(['position_id' => $otherInactive->id]))->assertUnprocessable()->assertJsonValidationErrors('position_id');
        $this->assertSame(0, $this->countEmployees());

        $this->withToken($this->hrToken)->postJson($this->hireUrl($application), $this->buildHirePayload(['position_id' => $openingPosition->id]))->assertCreated();
        $this->assertSame(1, $this->countEmployees());
    }

    public function test_hire_field_validation_refuses_missing_and_bad_values_and_creates_nothing(): void
    {
        $application = $this->createOfferApplication();
        $inactiveDepartment = Department::factory()->inactive()->create();
        $badPayloads = [
            'hire_date' => ['hire_date' => null],
            'position_id' => ['position_id' => null],
            'department_id' => ['department_id' => $inactiveDepartment->id],
            'employment_type' => ['employment_type' => 'volunteer'],
            'pay_basis' => ['pay_basis' => 'yearly'],
            'rate' => ['rate' => 0],
            'onboarding_template_id' => ['onboarding_template_id' => 999999],
        ];

        foreach ($badPayloads as $field => $override) {
            $this->withToken($this->hrToken)->postJson($this->hireUrl($application), $this->buildHirePayload($override))->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        foreach (['1.234', '1000000000', '-5'] as $badRate) {
            $this->withToken($this->hrToken)->postJson($this->hireUrl($application), $this->buildHirePayload(['rate' => $badRate]))->assertUnprocessable()->assertJsonValidationErrors('rate');
        }

        $this->withToken($this->hrToken)->postJson(self::APPLICATIONS_URL.'/999999/hire', $this->buildHirePayload())->assertNotFound();
        $this->assertSame(0, $this->countEmployees());
        $this->assertSame('offer', $application->fresh()->stage);
    }

    public function test_a_missing_resume_type_rolls_everything_back_and_leaves_no_copied_file(): void
    {
        $applicantId = $this->uploadApplicantResume($this->hrToken)->json('applicant.id');
        $application = Application::factory()->atStage('offer')->create(['applicant_id' => $applicantId]);
        $applicantPath = $application->applicant->file_path;
        HrDocumentType::withSameName(HrDocumentType::RESUME_NAME)->delete();

        $this->withToken($this->hrToken)->postJson($this->hireUrl($application), $this->buildHirePayload())
            ->assertUnprocessable()->assertJsonPath('errors.application.0', ApplicantHirer::RESUME_TYPE_MISSING_MESSAGE);

        $this->assertSame(0, $this->countEmployees());
        $this->assertSame(0, EmployeeAuditLog::count());
        $this->assertSame('offer', $application->fresh()->stage);
        $this->assertNull($application->fresh()->hired_employee_id);
        $this->assertSame([$applicantPath], Storage::disk(config('hr.disk'))->allFiles());

        HrDocumentType::factory()->create(['name' => HrDocumentType::RESUME_NAME]);
        $this->withToken($this->hrToken)->postJson($this->hireUrl($application), $this->buildHirePayload())->assertCreated()->assertJsonPath('employee.employee_no', 'EMP-0001');
    }
}
