<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Concerns\InteractsWithHr;
use Tests\TestCase;

class HrEmployeeSensitiveDataTest extends TestCase
{
    use InteractsWithHr;
    use RefreshDatabase;

    private const MASKED_VALUES = [
        'tin' => '•••-•••-789',
        'sss_no' => '••-•••••89-0',
        'philhealth_no' => '••-•••••••01-2',
        'pagibig_mid' => '••••-••••-•012',
        'bank_account_no' => '•••••••••012',
    ];

    private const CLEAR_VALUES = [
        'tin' => self::TIN,
        'sss_no' => self::SSS_NO,
        'philhealth_no' => self::PHILHEALTH_NO,
        'pagibig_mid' => self::PAGIBIG_MID,
        'bank_account_no' => self::BANK_ACCOUNT_NO,
    ];

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    public function test_stored_values_are_encrypted_and_decrypt_to_the_formatted_value(): void
    {
        $employeeId = $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload())->json('employee.id');
        $storedRow = DB::table('employees')->where('id', $employeeId)->first();

        foreach (self::CLEAR_VALUES as $field => $clearValue) {
            $this->assertNotSame($clearValue, $storedRow->{$field});
            $this->assertSame($clearValue, Crypt::decryptString($storedRow->{$field}));
            $this->assertSame($clearValue, Employee::find($employeeId)->{$field});
        }
    }

    public function test_spaced_and_dashed_input_is_normalised(): void
    {
        $employeeId = $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload([
            'tin' => '123 456 789 012',
            'sss_no' => '1234567890',
            'philhealth_no' => '12 345678901 2',
            'pagibig_mid' => '123456789012',
            'bank_account_no' => '1234 5678-9012',
        ]))->assertCreated()->json('employee.id');
        $storedEmployee = Employee::find($employeeId);

        $this->assertSame('123-456-789-012', $storedEmployee->tin);
        $this->assertSame('12-3456789-0', $storedEmployee->sss_no);
        $this->assertSame(self::PHILHEALTH_NO, $storedEmployee->philhealth_no);
        $this->assertSame(self::PAGIBIG_MID, $storedEmployee->pagibig_mid);
        $this->assertSame(self::BANK_ACCOUNT_NO, $storedEmployee->bank_account_no);
    }

    public function test_list_show_create_and_update_bodies_are_masked(): void
    {
        $createResponse = $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload())->assertCreated();
        $employeeId = $createResponse->json('employee.id');
        $showResponse = $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'/'.$employeeId)->assertOk();
        $updateResponse = $this->withToken($this->hrToken)->putJson(self::HR_EMPLOYEES_URL.'/'.$employeeId, $this->buildUpdatePayload())->assertOk();
        $listResponse = $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL)->assertOk();

        foreach ([$createResponse, $showResponse, $updateResponse] as $maskedResponse) {
            foreach (self::MASKED_VALUES as $field => $maskedValue) {
                $maskedResponse->assertJsonPath('employee.'.$field, $maskedValue);
            }
        }

        $this->assertSame(self::MASKED_TIN, $showResponse->json('employee.tin'));
        $this->assertStringNotContainsString('123456789', $listResponse->getContent());
        $this->assertArrayNotHasKey('tin', $listResponse->json('employees.0'));
    }

    public function test_reveal_returns_one_clear_value_and_writes_one_audit_row(): void
    {
        $employeeId = $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload())->json('employee.id');

        foreach (self::CLEAR_VALUES as $field => $clearValue) {
            $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL.'/'.$employeeId.'/reveal', ['field' => $field])
                ->assertOk()
                ->assertExactJson(['field' => $field, 'value' => $clearValue]);
            $this->assertSame(1, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_REVEAL)->where('changed_fields', json_encode([$field]))->count());
        }

        $this->assertSame(5, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_REVEAL)->count());
    }

    public function test_reveal_of_an_invalid_field_is_refused_without_an_audit_row(): void
    {
        $employee = Employee::factory()->create();

        $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL.'/'.$employee->id.'/reveal', ['field' => 'last_name'])->assertUnprocessable()->assertJsonValidationErrors('field');
        $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL.'/'.$employee->id.'/reveal', [])->assertUnprocessable()->assertJsonValidationErrors('field');
        $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/reveal', ['field' => 'tin'])->assertNotFound();
        $this->assertSame(0, EmployeeAuditLog::count());
    }

    public function test_reveal_of_an_unset_field_returns_null_and_still_audits(): void
    {
        $employee = Employee::factory()->create();

        $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL.'/'.$employee->id.'/reveal', ['field' => 'tin'])
            ->assertOk()
            ->assertExactJson(['field' => 'tin', 'value' => null]);
        $this->assertSame(1, EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_REVEAL)->count());
    }

    public function test_show_writes_a_view_sensitive_row(): void
    {
        $employee = Employee::factory()->create();

        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'/'.$employee->id)->assertOk();

        $auditRow = EmployeeAuditLog::firstOrFail();
        $this->assertSame(EmployeeAuditLog::ACTION_VIEW_SENSITIVE, $auditRow->action);
        $this->assertSame(Employee::PAY_PROFILE_FIELDS, $auditRow->changed_fields);
        $this->assertSame($employee->id, $auditRow->employee_id);
        $this->assertNotNull($auditRow->actor_user_id);
    }

    public function test_create_audit_row_lists_names_not_values(): void
    {
        $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload())->assertCreated();

        $auditRow = EmployeeAuditLog::firstOrFail();
        $rawChangedFields = DB::table('employee_audit_logs')->value('changed_fields');

        $this->assertSame(EmployeeAuditLog::ACTION_CREATE, $auditRow->action);
        $this->assertContains('tin', $auditRow->changed_fields);
        $this->assertContains('bank_account_no', $auditRow->changed_fields);
        $this->assertContains('last_name', $auditRow->changed_fields);
        $this->assertNotContains('suffix', $auditRow->changed_fields);
        $this->assertDoesNotMatchRegularExpression('/[0-9]{6}/', $rawChangedFields);
        $this->assertStringNotContainsString('Dela Cruz', $rawChangedFields);
    }

    public function test_update_writes_only_the_dirty_names(): void
    {
        $employeeId = $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload())->json('employee.id');

        $this->withToken($this->hrToken)->putJson(self::HR_EMPLOYEES_URL.'/'.$employeeId, $this->buildUpdatePayload(['last_name' => 'Reyes', 'bank_account_no' => '999988887777']))->assertOk();

        $updateRow = EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_UPDATE)->firstOrFail();
        $this->assertEqualsCanonicalizing(['last_name', 'bank_account_no'], $updateRow->changed_fields);
    }

    public function test_update_keeps_absent_ids_and_rejects_masked_input(): void
    {
        $employeeId = $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload())->json('employee.id');
        $payloadWithoutIds = $this->buildUpdatePayload();
        unset($payloadWithoutIds['tin'], $payloadWithoutIds['sss_no'], $payloadWithoutIds['bank_account_no']);

        $this->withToken($this->hrToken)->putJson(self::HR_EMPLOYEES_URL.'/'.$employeeId, $payloadWithoutIds)->assertOk();
        $this->assertSame(self::TIN, Employee::find($employeeId)->tin);
        $this->assertSame(self::BANK_ACCOUNT_NO, Employee::find($employeeId)->bank_account_no);

        $this->withToken($this->hrToken)->putJson(self::HR_EMPLOYEES_URL.'/'.$employeeId, $this->buildUpdatePayload(['tin' => self::MASKED_TIN]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tin');
        $this->assertSame(self::TIN, Employee::find($employeeId)->tin);

        $this->withToken($this->hrToken)->putJson(self::HR_EMPLOYEES_URL.'/'.$employeeId, $this->buildUpdatePayload(['tin' => null, 'payment_method' => 'cash', 'bank_account_no' => null]))->assertOk();
        $this->assertNull(Employee::find($employeeId)->tin);
        $this->assertNull(Employee::find($employeeId)->bank_account_no);
    }

    public function test_a_failure_after_the_insert_leaves_nothing_half_saved(): void
    {
        EmployeeAuditLog::creating(fn () => throw new RuntimeException('forced failure after the insert'));

        $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload())->assertStatus(500);

        $this->assertSame(0, Employee::count());
        $this->assertSame(0, DB::table('employee_audit_logs')->count());
        $this->assertSame(0, DB::table('receipt_counters')->where('series', 'employee')->count());
    }
}
