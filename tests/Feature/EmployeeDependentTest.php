<?php

namespace Tests\Feature;

use App\Http\Controllers\HrEmployeeController;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\EmployeeDependent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithBenefits;
use Tests\TestCase;

class EmployeeDependentTest extends TestCase
{
    use InteractsWithBenefits;
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
        $this->employee = Employee::factory()->create();
    }

    private function buildListUrl(int $employeeId): string
    {
        return self::HR_EMPLOYEES_URL.'/'.$employeeId.'/dependents';
    }

    /** @return array<string, mixed> */
    private function buildPayload(array $overrides = []): array
    {
        return ['last_name' => 'Reyes', 'first_name' => 'Ana', 'relationship' => 'child', 'birth_date' => '2016-02-29', 'sex' => 'female', 'is_pwd' => false, ...$overrides];
    }

    private function createDependent(array $fields = []): EmployeeDependent
    {
        return EmployeeDependent::factory()->create(['employee_id' => $this->employee->id, ...$fields]);
    }

    private function findAuditFields(string $action): array
    {
        return EmployeeAuditLog::where('employee_id', $this->employee->id)->where('action', $action)->firstOrFail()->changed_fields;
    }

    public function test_the_list_is_ordered_by_name_with_the_documented_keys(): void
    {
        $this->createDependent(['last_name' => 'Zulu', 'first_name' => 'Ana']);
        $this->createDependent(['last_name' => 'Abad', 'first_name' => 'Ben']);
        $this->createDependent(['last_name' => 'Abad', 'first_name' => 'Ana']);
        EmployeeDependent::factory()->create();

        $response = $this->actAsHr()->getJson($this->buildListUrl($this->employee->id))->assertOk();

        $this->assertSame(['Abad Ana', 'Abad Ben', 'Zulu Ana'], array_map(fn (array $row) => $row['last_name'].' '.$row['first_name'], $response->json('dependents')));
        $this->assertSame(self::DEPENDENT_KEYS, array_keys($response->json('dependents.0')));
        $this->assertFalse($response->json('dependents.0.is_covered'));
    }

    public function test_create_returns_201_and_audits_the_filled_field_names(): void
    {
        $response = $this->actAsHr()->postJson($this->buildListUrl($this->employee->id), $this->buildPayload())->assertCreated();

        $this->assertSame(self::DEPENDENT_KEYS, array_keys($response->json('dependent')));
        $response->assertJsonPath('dependent.middle_name', null)->assertJsonPath('dependent.is_covered', false)->assertJsonPath('dependent.birth_date', '2016-02-29');
        $this->assertEqualsCanonicalizing(
            ['dependents.last_name', 'dependents.first_name', 'dependents.relationship', 'dependents.birth_date', 'dependents.sex', 'dependents.is_pwd'],
            $this->findAuditFields(EmployeeAuditLog::ACTION_CREATE),
        );
    }

    public function test_bad_input_is_refused_and_today_is_an_allowed_birth_date(): void
    {
        $url = $this->buildListUrl($this->employee->id);

        $this->actAsHr()->postJson($url, $this->buildPayload(['relationship' => 'cousin']))->assertUnprocessable()->assertJsonValidationErrors('relationship');
        $this->actAsHr()->postJson($url, $this->buildPayload(['birth_date' => '2030-09-21']))->assertUnprocessable()->assertJsonValidationErrors('birth_date');
        $this->actAsHr()->postJson($url, $this->buildPayload(['sex' => 'other']))->assertUnprocessable()->assertJsonValidationErrors('sex');
        $this->actAsHr()->postJson($url, $this->buildPayload(['birth_date' => '2030-09-20']))->assertCreated();
        $this->assertSame(1, EmployeeDependent::count());
    }

    public function test_update_audits_only_the_changed_names(): void
    {
        $dependent = $this->createDependent(['last_name' => 'Reyes', 'first_name' => 'Ana', 'birth_date' => '2016-02-29']);
        $url = self::DEPENDENT_URL.'/'.$dependent->id;

        $this->actAsHr()->putJson($url, $this->buildPayload())->assertOk();
        $this->assertSame(0, EmployeeAuditLog::count());

        $this->actAsHr()->putJson($url, $this->buildPayload(['first_name' => 'Anna', 'is_pwd' => true]))->assertOk()->assertJsonPath('dependent.first_name', 'Anna');
        $this->assertEqualsCanonicalizing(['dependents.first_name', 'dependents.is_pwd'], $this->findAuditFields(EmployeeAuditLog::ACTION_UPDATE));
    }

    public function test_delete_returns_204_and_audits(): void
    {
        $dependent = $this->createDependent();

        $this->actAsHr()->deleteJson(self::DEPENDENT_URL.'/'.$dependent->id)->assertNoContent();

        $this->assertSame(0, EmployeeDependent::count());
        $this->assertSame(['dependents'], $this->findAuditFields(EmployeeAuditLog::ACTION_UPDATE));
    }

    public function test_delete_is_refused_while_an_enrollment_in_force_covers_the_dependent(): void
    {
        $enrollment = $this->enrollWithDependents($this->employee, 1);
        $url = self::DEPENDENT_URL.'/'.$enrollment->dependents()->firstOrFail()->id;
        $refusal = ['message' => EmployeeDependent::COVERED_DELETE_MESSAGE];

        $this->actAsHr()->deleteJson($url)->assertUnprocessable()->assertExactJson($refusal);

        $enrollment->forceFill(['status' => 'ended', 'end_date' => '2030-10-31'])->save();
        $this->actAsHr()->deleteJson($url)->assertUnprocessable()->assertExactJson($refusal);

        $enrollment->forceFill(['end_date' => '2030-09-19'])->save();
        $this->actAsHr()->deleteJson($url)->assertNoContent();
        $this->assertSame(0, $enrollment->dependents()->count());
    }

    public function test_a_separated_employee_is_read_only(): void
    {
        $dependent = $this->createDependent();
        $this->employee->forceFill(['employment_status' => Employee::STATUS_SEPARATED, 'separation_date' => '2030-09-01'])->save();
        $refusal = ['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE];
        $url = self::DEPENDENT_URL.'/'.$dependent->id;

        $this->actAsHr()->postJson($this->buildListUrl($this->employee->id), $this->buildPayload())->assertUnprocessable()->assertExactJson($refusal);
        $this->actAsHr()->putJson($url, $this->buildPayload())->assertUnprocessable()->assertExactJson($refusal);
        $this->actAsHr()->deleteJson($url)->assertUnprocessable()->assertExactJson($refusal);
        $this->actAsHr()->getJson($this->buildListUrl($this->employee->id))->assertOk();
        $this->assertSame(1, EmployeeDependent::count());
    }

    public function test_a_missing_row_answers_404_after_the_input_is_valid(): void
    {
        $this->actAsHr()->postJson($this->buildListUrl(999), [])->assertUnprocessable();
        $this->actAsHr()->postJson($this->buildListUrl(999), $this->buildPayload())->assertNotFound();
        $this->actAsHr()->putJson(self::DEPENDENT_URL.'/999', $this->buildPayload())->assertNotFound();
        $this->actAsHr()->deleteJson(self::DEPENDENT_URL.'/999')->assertNotFound();
    }

    public function test_deleting_an_employee_without_history_removes_the_dependents(): void
    {
        $this->createDependent();

        $this->actAsHr()->deleteJson(self::HR_EMPLOYEES_URL.'/'.$this->employee->id)->assertNoContent();

        $this->assertSame(0, EmployeeDependent::count());
    }
}
