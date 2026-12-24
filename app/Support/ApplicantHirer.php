<?php

namespace App\Support;

use App\Http\Requests\HireApplicationRequest;
use App\Models\Applicant;
use App\Models\Application;
use App\Models\ApplicationStageEvent;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\HrDocumentType;
use App\Models\OnboardingChecklistTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Turns an offer-stage application into exactly one employee, in one transaction. */
class ApplicantHirer
{
    public const RESUME_REMARKS = 'Copied from the applicant resume.';

    public const RESUME_TYPE_MISSING_MESSAGE = 'Add an HR document type named Resume before hiring an applicant with a resume.';

    private const TEMPLATE_FIELD = 'onboarding_template_id';

    private const DOCUMENT_AUDIT_FIELDS = ['documents'];

    private const RATE_AUDIT_FIELDS = ['rate'];

    private const EMPLOYEE_COLUMNS = ['last_name', 'first_name', 'middle_name', 'birth_date', 'address', 'contact'];

    /** @var list<string> */
    private array $copiedPaths = [];

    public function __construct(private readonly HireApplicationRequest $request) {}

    /**
     * @return array{0: Application, 1: Employee}
     */
    public function hire(Application $application): array
    {
        $fileStore = new HrFileStore($application->applicant);

        try {
            [$hiredApplication, $employee, $committedPath] = DB::transaction(fn () => $this->hireWithinLock($application->applicant_id, $application->id), Employee::TRANSACTION_ATTEMPTS);
        } catch (Throwable $failure) {
            $this->deleteCopies($fileStore, null);

            throw $failure;
        }

        // earlier attempts of a retried transaction may have copied the file too
        $this->deleteCopies($fileStore, $committedPath);

        return [$hiredApplication, $employee];
    }

    /**
     * @return array{0: Application, 1: Employee, 2: string|null} the hired application, the new employee and the path of the copied resume
     */
    private function hireWithinLock(int $applicantId, int $applicationId): array
    {
        $applicant = Applicant::lockForUpdate()->findOrFail($applicantId);
        $application = Application::lockForUpdate()->findOrFail($applicationId);
        $this->rejectUnhirable($applicant, $application);

        $employee = $this->createEmployee($applicant);
        $this->recordRate($employee);
        $this->markHired($application, $employee);
        $resumePath = $this->copyResume($applicant, $employee);
        $this->createChecklist($employee);

        return [$application, $employee, $resumePath];
    }

    private function rejectUnhirable(Applicant $applicant, Application $application): void
    {
        if ($application->stage !== Application::STAGE_OFFER) {
            throw ValidationException::withMessages(['application' => Application::NOT_AT_OFFER_MESSAGE]);
        }

        if (Application::where('applicant_id', $applicant->id)->whereNotNull('hired_employee_id')->exists()) {
            throw ValidationException::withMessages(['application' => Application::APPLICANT_HIRED_MESSAGE]);
        }
    }

    private function createEmployee(Applicant $applicant): Employee
    {
        $employeeAttributes = [
            ...$applicant->only(self::EMPLOYEE_COLUMNS),
            'personal_email' => $applicant->email,
            'department_id' => $this->request->validated('department_id'),
            'position_id' => $this->request->validated('position_id'),
            'employment_type' => $this->request->validated('employment_type'),
            'hire_date' => $this->request->validated('hire_date'),
            'pay_basis' => $this->request->validated('pay_basis'),
        ];
        $employee = new Employee($employeeAttributes);
        $employee->forceFill([
            'employee_no' => EmployeeNumberAllocator::allocateNext(),
            'employment_status' => Employee::STATUS_ACTIVE,
        ])->save();
        $employee->assignDefaultPaySchedule();
        $employee->assignDefaultWorkSchedule();

        $filledNames = array_keys(array_filter($employeeAttributes, fn ($attributeValue) => $attributeValue !== null));
        (new EmployeeAuditTrail($this->request, $employee))->record(EmployeeAuditLog::ACTION_CREATE, $filledNames);

        return $employee;
    }

    private function recordRate(Employee $employee): void
    {
        $employee->rateChanges()->create([
            'pay_basis' => $employee->pay_basis,
            'rate' => $this->request->validated('rate'),
            'effective_date' => $this->request->validated('hire_date'),
            'reason' => Application::HIRE_RATE_REASON,
            'recorded_by_user_id' => $this->request->user()->id,
        ]);
        (new EmployeeAuditTrail($this->request, $employee))->record(EmployeeAuditLog::ACTION_RATE_CHANGE, self::RATE_AUDIT_FIELDS);
    }

    private function markHired(Application $application, Employee $employee): void
    {
        $application->forceFill(['hired_employee_id' => $employee->id]);
        $application->changeStage(new ApplicationStageEvent(['user_id' => $this->request->user()->id, 'to_stage' => Application::STAGE_HIRED]));
    }

    // a missing source file skips the copy; the applicant keeps its own file either way
    private function copyResume(Applicant $applicant, Employee $employee): ?string
    {
        if ($applicant->file_path === null || ! Storage::disk(config('hr.disk'))->exists($applicant->file_path)) {
            return null;
        }

        $resumeType = HrDocumentType::withSameName(HrDocumentType::RESUME_NAME)->first();

        if ($resumeType === null) {
            throw ValidationException::withMessages(['application' => self::RESUME_TYPE_MISSING_MESSAGE]);
        }

        $fileAttributes = (new HrFileStore($employee))->copyApplicantFile($applicant);
        $this->copiedPaths[] = $fileAttributes['file_path'];
        $employee->documents()->create([
            ...$fileAttributes,
            'hr_document_type_id' => $resumeType->id,
            'remarks' => self::RESUME_REMARKS,
            'uploaded_by_user_id' => $this->request->user()->id,
        ]);
        (new EmployeeAuditTrail($this->request, $employee))->record(EmployeeAuditLog::ACTION_UPDATE, self::DOCUMENT_AUDIT_FIELDS);

        return $fileAttributes['file_path'];
    }

    // key absent: the default template; key present: the picked one, or none when null
    private function createChecklist(Employee $employee): void
    {
        if (! $this->request->has(self::TEMPLATE_FIELD)) {
            OnboardingChecklistTemplate::where('is_default', true)->first()?->instantiateFor($employee);

            return;
        }

        $templateId = $this->request->validated(self::TEMPLATE_FIELD);

        if ($templateId !== null) {
            OnboardingChecklistTemplate::findOrFail($templateId)->instantiateFor($employee);
        }
    }

    private function deleteCopies(HrFileStore $fileStore, ?string $committedPath): void
    {
        foreach ($this->copiedPaths as $copiedPath) {
            if ($copiedPath !== $committedPath) {
                $fileStore->deleteFile($copiedPath);
            }
        }

        $this->copiedPaths = [];
    }
}
