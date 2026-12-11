<?php

namespace Tests\Feature;

use App\Http\Controllers\HrEmployeeController;
use App\Http\Requests\SeparateHrEmployeeRequest;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\EmploymentContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithHr;
use Tests\TestCase;

class HrEmployeeSeparationTest extends TestCase
{
    use InteractsWithHr;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    private function separateUrl(Employee $employee): string
    {
        return self::HR_EMPLOYEES_URL.'/'.$employee->id.'/separate';
    }

    public function test_separate_sets_the_status_date_and_reason_and_audits(): void
    {
        $employee = Employee::factory()->create();

        $this->withToken($this->hrToken)->putJson($this->separateUrl($employee), ['separation_date' => '2026-06-30', 'separation_reason' => 'Resigned'])
            ->assertOk()
            ->assertJsonPath('employee.employment_status', Employee::STATUS_SEPARATED)
            ->assertJsonPath('employee.separation_date', '2026-06-30')
            ->assertJsonPath('employee.separation_reason', 'Resigned');

        $this->assertSame(Employee::STATUS_SEPARATED, $employee->fresh()->employment_status);
        $auditRow = EmployeeAuditLog::where('action', EmployeeAuditLog::ACTION_UPDATE)->firstOrFail();
        $this->assertEqualsCanonicalizing(['employment_status', 'separation_date', 'separation_reason'], $auditRow->changed_fields);
    }

    public function test_a_separated_employee_leaves_active_lists_but_stays_reportable(): void
    {
        $employee = Employee::factory()->create();
        EmploymentContract::factory()->create(['employee_id' => $employee->id, 'end_date' => today()->addDays(5)->toDateString()]);
        $this->withToken($this->hrToken)->getJson(self::EXPIRING_CONTRACTS_URL)->assertJsonPath('meta.total', 1);

        $this->withToken($this->hrToken)->putJson($this->separateUrl($employee), ['separation_date' => '2026-06-30', 'separation_reason' => 'Resigned'])->assertOk();

        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL)->assertJsonPath('meta.total', 0);
        $this->withToken($this->hrToken)->getJson(self::EXPIRING_CONTRACTS_URL)->assertJsonPath('meta.total', 0);
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'?status=separated')->assertJsonPath('meta.total', 1);
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'/'.$employee->id)->assertOk()->assertJsonPath('employee.employment_status', Employee::STATUS_SEPARATED);
    }

    public function test_separating_twice_is_refused_with_a_message(): void
    {
        $employee = Employee::factory()->create();
        $separateBody = ['separation_date' => '2026-06-30', 'separation_reason' => 'Resigned'];

        $this->withToken($this->hrToken)->putJson($this->separateUrl($employee), $separateBody)->assertOk();
        $this->withToken($this->hrToken)->putJson($this->separateUrl($employee), $separateBody)
            ->assertUnprocessable()
            ->assertExactJson(['message' => HrEmployeeController::ALREADY_SEPARATED_MESSAGE]);
        $this->withToken($this->hrToken)->putJson(self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID.'/separate', $separateBody)->assertNotFound();
    }

    public function test_separation_date_may_equal_but_not_precede_the_hire_date(): void
    {
        $employee = Employee::factory()->create(['hire_date' => '2020-01-15']);

        $this->withToken($this->hrToken)->putJson($this->separateUrl($employee), ['separation_date' => '2020-01-14', 'separation_reason' => 'Resigned'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.separation_date.0', SeparateHrEmployeeRequest::BEFORE_HIRE_MESSAGE);
        $this->withToken($this->hrToken)->putJson($this->separateUrl($employee), ['separation_date' => '2020-01-15', 'separation_reason' => 'Resigned'])->assertOk();
    }

    public function test_separation_reason_and_date_are_required(): void
    {
        $employee = Employee::factory()->create();

        $this->withToken($this->hrToken)->putJson($this->separateUrl($employee), ['separation_date' => '2026-06-30'])->assertUnprocessable()->assertJsonValidationErrors('separation_reason');
        $this->withToken($this->hrToken)->putJson($this->separateUrl($employee), ['separation_reason' => 'Resigned'])->assertUnprocessable()->assertJsonValidationErrors('separation_date');
        $this->withToken($this->hrToken)->putJson($this->separateUrl($employee), ['separation_date' => '30/06/2026', 'separation_reason' => str_repeat('a', 501)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['separation_date', 'separation_reason']);
        $this->assertSame(Employee::STATUS_ACTIVE, $employee->fresh()->employment_status);
    }

    public function test_an_employee_without_a_hire_date_needs_one_before_separation(): void
    {
        $employee = Employee::factory()->create(['hire_date' => null]);
        $separateBody = ['separation_date' => '2026-06-30', 'separation_reason' => 'Resigned'];

        $this->withToken($this->hrToken)->putJson($this->separateUrl($employee), $separateBody)
            ->assertUnprocessable()
            ->assertJsonPath('errors.separation_date.0', 'Set the hire date first.');

        $this->withToken($this->hrToken)->putJson(self::HR_EMPLOYEES_URL.'/'.$employee->id, $this->buildUpdatePayload(['hire_date' => '2020-01-15']))->assertOk();
        $this->withToken($this->hrToken)->putJson($this->separateUrl($employee), $separateBody)->assertOk();
    }
}
