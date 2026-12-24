<?php

namespace Tests\Feature\Concerns;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

trait InteractsWithHr
{
    use InteractsWithFees;

    private const HR_URL = '/api/mis/hr';

    private const DEPARTMENTS_URL = self::HR_URL.'/departments';

    private const POSITIONS_URL = self::HR_URL.'/positions';

    private const DOCUMENT_TYPES_URL = self::HR_URL.'/document-types';

    private const HR_EMPLOYEES_URL = self::HR_URL.'/employees';

    private const LINKABLE_USERS_URL = self::HR_URL.'/linkable-users';

    private const AUDIT_LOGS_URL = self::HR_URL.'/audit-logs';

    private const DOCUMENTS_URL = self::HR_URL.'/documents';

    private const CONTRACTS_URL = self::HR_URL.'/contracts';

    private const EXPIRING_CONTRACTS_URL = self::HR_URL.'/contracts/expiring';

    private const DEPARTMENT_NAME = 'Registrar Office';

    private const DEPARTMENT_CODE = 'REG';

    private const POSITION_TITLE = 'Guidance Counselor';

    private const TIN = '123-456-789';

    private const SSS_NO = '12-3456789-0';

    private const PHILHEALTH_NO = '12-345678901-2';

    private const PAGIBIG_MID = '1234-5678-9012';

    private const BANK_ACCOUNT_NO = '123456789012';

    private const MASKED_TIN = '•••-•••-789';

    private const PAGE_META_KEYS = ['current_page', 'last_page', 'per_page', 'total'];

    private const ROW_KEYS = ['id', 'employee_no', 'last_name', 'first_name', 'middle_name', 'suffix', 'department', 'position', 'employment_type', 'employment_status', 'hire_date', 'user', 'rfid'];

    private const EMPLOYEE_KEYS = [
        'id', 'employee_no', 'last_name', 'first_name', 'middle_name', 'suffix', 'department', 'position', 'employment_type', 'employment_status', 'hire_date', 'user', 'rfid',
        'sex', 'birth_date', 'civil_status', 'address', 'contact', 'personal_email', 'emergency_contact_name', 'emergency_contact_relationship', 'emergency_contact_number',
        'regularization_date', 'separation_date', 'separation_reason', 'tin', 'sss_no', 'philhealth_no', 'pagibig_mid', 'is_substituted_filing', 'is_minimum_wage_earner',
        'pay_basis', 'current_rate', 'payment_method', 'bank_name', 'bank_account_no', 'created_at', 'updated_at',
    ];

    private const CATALOG_KEYS = ['id', 'name', 'description', 'is_employee_visible', 'is_active', 'is_used', 'created_at', 'updated_at'];

    private const DEPARTMENT_KEYS = ['id', 'name', 'code', 'is_active', 'head', 'is_used', 'created_at', 'updated_at'];

    private const POSITION_KEYS = ['id', 'title', 'department', 'is_active', 'is_used', 'created_at', 'updated_at'];

    private const RATE_CHANGE_KEYS = ['id', 'pay_basis', 'rate', 'effective_date', 'reason', 'approved_by', 'recorded_by', 'created_at'];

    private const DOCUMENT_KEYS = ['id', 'employee_id', 'document_type', 'issue_date', 'expiry_date', 'remarks', 'file_name', 'file_mime', 'file_size', 'created_at', 'updated_at'];

    private const CONTRACT_KEYS = ['id', 'employee', 'contract_type', 'position', 'start_date', 'end_date', 'rate_at_signing', 'remarks', 'file_name', 'file_mime', 'file_size', 'created_at', 'updated_at'];

    private const AUDIT_LOG_KEYS = ['id', 'employee', 'actor', 'action', 'changed_fields', 'ip_address', 'created_at'];

    private function createHrToken(): string
    {
        return $this->createTokenFor(User::factory()->hr()->create(['email' => 'hr@school.test']));
    }

    private function createHrAdminToken(): string
    {
        return $this->createTokenFor(User::factory()->admin()->create(['email' => 'acting@admin.test']));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildEmployeePayload(array $overrides = []): array
    {
        return [
            'last_name' => 'Dela Cruz',
            'first_name' => 'Juan',
            'middle_name' => 'Santos',
            'suffix' => null,
            'sex' => 'male',
            'birth_date' => '1990-05-20',
            'civil_status' => 'single',
            'address' => '12 Rizal Street',
            'contact' => '09171234567',
            'personal_email' => 'juan@example.test',
            'emergency_contact_name' => 'Maria Dela Cruz',
            'emergency_contact_relationship' => 'Mother',
            'emergency_contact_number' => '09181234567',
            'department_id' => null,
            'position_id' => null,
            'employment_type' => 'regular',
            'hire_date' => '2020-01-15',
            'regularization_date' => '2020-07-15',
            'tin' => self::TIN,
            'sss_no' => self::SSS_NO,
            'philhealth_no' => self::PHILHEALTH_NO,
            'pagibig_mid' => self::PAGIBIG_MID,
            'is_substituted_filing' => false,
            'is_minimum_wage_earner' => false,
            'pay_basis' => 'monthly',
            'payment_method' => 'bank',
            'bank_name' => 'Metro Bank',
            'bank_account_no' => self::BANK_ACCOUNT_NO,
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildUpdatePayload(array $overrides = []): array
    {
        return $this->buildEmployeePayload(['employment_status' => Employee::STATUS_ACTIVE, ...$overrides]);
    }

    private function fakeHrDisk(): void
    {
        Storage::fake(config('hr.disk'));
    }

    private function makePdf(string $fileName = 'resume.pdf', int $kilobytes = 10): UploadedFile
    {
        return UploadedFile::fake()->create($fileName, $kilobytes, 'application/pdf');
    }

    private function findStoredFilePaths(): array
    {
        return Storage::disk(config('hr.disk'))->allFiles();
    }
}
