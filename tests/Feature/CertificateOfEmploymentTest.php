<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\Position;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithYearEndPayroll;
use Tests\TestCase;

class CertificateOfEmploymentTest extends TestCase
{
    use InteractsWithYearEndPayroll;
    use RefreshDatabase;

    private const CERTIFICATE_KEYS = [
        'employee_no', 'last_name', 'first_name', 'middle_name', 'suffix', 'position_title', 'department_name',
        'employment_type', 'employment_status', 'hire_date', 'separation_date', 'issue_date',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    public function test_the_certificate_has_exactly_the_contract_keys_and_no_pay_data(): void
    {
        $employee = $this->createSeparatedEmployee('2091-06-30');
        $employee->forceFill(['position_id' => Position::factory()->create(['title' => 'Registrar Clerk'])->id])->save();
        $auditCount = EmployeeAuditLog::count();

        $response = $this->actAsHr()->getJson(self::EMPLOYEES_URL.'/'.$employee->id.'/certificate-of-employment')->assertOk();

        $certificate = $response->json('certificate_of_employment');
        $this->assertSame(['certificate_of_employment'], array_keys($response->json()));
        $this->assertSame(self::CERTIFICATE_KEYS, array_keys($certificate));
        $this->assertSame(['Registrar Clerk', 'separated', '2020-01-06', '2091-06-30', '2030-09-20', $employee->employee_no], [
            $certificate['position_title'], $certificate['employment_status'], $certificate['hire_date'], $certificate['separation_date'], $certificate['issue_date'], $certificate['employee_no'],
        ]);
        $this->assertSame([], array_intersect(array_keys($certificate), ['rate', 'current_rate', 'pay_basis', 'separation_reason', 'tin', 'sss_no']));
        $this->assertSame($auditCount, EmployeeAuditLog::count());
    }

    public function test_an_active_employee_has_no_separation_date_and_an_unknown_id_is_404(): void
    {
        $employee = Employee::factory()->create(['hire_date' => '2020-01-06']);

        $this->actAsHr()->getJson(self::EMPLOYEES_URL.'/'.$employee->id.'/certificate-of-employment')->assertOk()
            ->assertJsonPath('certificate_of_employment.separation_date', null)->assertJsonPath('certificate_of_employment.employment_status', 'active');
        $this->actAsHr()->getJson(self::EMPLOYEES_URL.'/999999/certificate-of-employment')->assertNotFound();
    }
}
