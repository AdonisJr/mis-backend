<?php

namespace Tests\Feature;

use App\Http\Controllers\DepartmentController;
use App\Http\Requests\StoreDepartmentRequest;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Position;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithHr;
use Tests\TestCase;

class DepartmentCrudTest extends TestCase
{
    use InteractsWithHr;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    public function test_list_searches_filters_by_status_and_paginates(): void
    {
        Department::factory()->count(16)->create();
        Department::factory()->create(['name' => 'Alpha Wing', 'code' => 'ALW']);
        Department::factory()->inactive()->create(['name' => 'Closed Wing', 'code' => 'CLW']);

        $this->withToken($this->hrToken)->getJson(self::DEPARTMENTS_URL)
            ->assertOk()
            ->assertJsonCount(15, 'departments')
            ->assertJsonPath('meta.total', 18)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('departments.0.name', 'Alpha Wing');
        $this->assertSame(self::PAGE_META_KEYS, array_keys($this->withToken($this->hrToken)->getJson(self::DEPARTMENTS_URL)->json('meta')));
        $this->withToken($this->hrToken)->getJson(self::DEPARTMENTS_URL.'?search=wing')->assertJsonPath('meta.total', 2);
        $this->withToken($this->hrToken)->getJson(self::DEPARTMENTS_URL.'?search=clw')->assertJsonPath('departments.0.name', 'Closed Wing');
        $this->withToken($this->hrToken)->getJson(self::DEPARTMENTS_URL.'?status=inactive')->assertJsonPath('meta.total', 1);
        $this->withToken($this->hrToken)->getJson(self::DEPARTMENTS_URL.'?status=bogus')->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_show_returns_the_exact_keys_and_head(): void
    {
        $headEmployee = Employee::factory()->create();
        $department = Department::factory()->create(['head_employee_id' => $headEmployee->id]);

        $showResponse = $this->withToken($this->hrToken)->getJson(self::DEPARTMENTS_URL.'/'.$department->id)->assertOk();

        $this->assertSame(self::DEPARTMENT_KEYS, array_keys($showResponse->json('department')));
        $showResponse->assertJsonPath('department.head', [
            'id' => $headEmployee->id,
            'employee_no' => $headEmployee->employee_no,
            'first_name' => $headEmployee->first_name,
            'last_name' => $headEmployee->last_name,
        ]);
    }

    public function test_create_returns_201_with_an_upper_cased_code(): void
    {
        $this->withToken($this->hrToken)
            ->postJson(self::DEPARTMENTS_URL, ['name' => self::DEPARTMENT_NAME, 'code' => ' reg '])
            ->assertCreated()
            ->assertJsonPath('department.name', self::DEPARTMENT_NAME)
            ->assertJsonPath('department.code', self::DEPARTMENT_CODE)
            ->assertJsonPath('department.is_active', true)
            ->assertJsonPath('department.head', null)
            ->assertJsonPath('department.is_used', false);
        $this->assertDatabaseHas('departments', ['name' => self::DEPARTMENT_NAME, 'code' => self::DEPARTMENT_CODE]);
    }

    public function test_create_rejects_invalid_fields(): void
    {
        $separatedHead = Employee::factory()->separated()->create();
        $invalidCases = [
            'name' => [['code' => 'X'], 'name'],
            'long name' => [['name' => str_repeat('a', 151)], 'name'],
            'long code' => [['name' => 'Valid', 'code' => str_repeat('a', 21)], 'code'],
            'unknown head' => [['name' => 'Valid', 'head_employee_id' => 9999], 'head_employee_id'],
            'separated head' => [['name' => 'Valid', 'head_employee_id' => $separatedHead->id], 'head_employee_id'],
        ];

        foreach ($invalidCases as [$invalidBody, $errorField]) {
            $this->withToken($this->hrToken)->postJson(self::DEPARTMENTS_URL, $invalidBody)->assertUnprocessable()->assertJsonValidationErrors($errorField);
        }

        $this->withToken($this->hrToken)->postJson(self::DEPARTMENTS_URL, ['name' => 'Valid', 'head_employee_id' => $separatedHead->id])
            ->assertJsonPath('errors.head_employee_id.0', StoreDepartmentRequest::HEAD_SEPARATED_MESSAGE);
        $this->assertSame(0, Department::count());
    }

    public function test_duplicate_name_is_rejected_ignoring_case(): void
    {
        Department::factory()->create(['name' => 'Finance Office']);

        $this->withToken($this->hrToken)->postJson(self::DEPARTMENTS_URL, ['name' => 'FINANCE office'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', StoreDepartmentRequest::NAME_TAKEN_MESSAGE);
    }

    public function test_duplicate_code_is_rejected_ignoring_case(): void
    {
        Department::factory()->create(['code' => 'FIN']);

        $this->withToken($this->hrToken)->postJson(self::DEPARTMENTS_URL, ['name' => 'Another Office', 'code' => 'fin'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', StoreDepartmentRequest::CODE_TAKEN_MESSAGE);
    }

    public function test_update_keeps_its_own_name_and_rejects_another(): void
    {
        $department = Department::factory()->create(['name' => 'Finance Office', 'code' => 'FIN']);
        Department::factory()->create(['name' => 'Library', 'code' => 'LIB']);

        $this->withToken($this->hrToken)->putJson(self::DEPARTMENTS_URL.'/'.$department->id, ['name' => 'finance office', 'code' => 'fin'])
            ->assertOk()
            ->assertJsonPath('department.name', 'finance office');
        $this->withToken($this->hrToken)->putJson(self::DEPARTMENTS_URL.'/'.$department->id, ['name' => 'Library'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
        $this->assertSame('FIN', $department->fresh()->code);
        $this->withToken($this->hrToken)->putJson(self::DEPARTMENTS_URL.'/'.$department->id, ['name' => 'Finance Office'])->assertOk()->assertJsonPath('department.code', null);
    }

    public function test_deactivate_and_reactivate_always_succeed(): void
    {
        $department = Department::factory()->create();
        Employee::factory()->create(['department_id' => $department->id]);

        $this->withToken($this->hrToken)->putJson(self::DEPARTMENTS_URL.'/'.$department->id.'/deactivate')
            ->assertOk()
            ->assertJsonPath('department.is_active', false);
        $this->withToken($this->hrToken)->putJson(self::DEPARTMENTS_URL.'/'.$department->id.'/reactivate')
            ->assertOk()
            ->assertJsonPath('department.is_active', true);
    }

    public function test_unused_department_can_be_deleted(): void
    {
        $department = Department::factory()->create();

        $this->withToken($this->hrToken)->deleteJson(self::DEPARTMENTS_URL.'/'.$department->id)->assertNoContent();
        $this->assertModelMissing($department);
    }

    public function test_department_used_by_employee_cannot_be_deleted(): void
    {
        $department = Department::factory()->create();
        Employee::factory()->separated()->create(['department_id' => $department->id]);

        $this->withToken($this->hrToken)->deleteJson(self::DEPARTMENTS_URL.'/'.$department->id)
            ->assertUnprocessable()
            ->assertExactJson(['message' => DepartmentController::USED_DELETE_MESSAGE]);
        $this->assertModelExists($department);
    }

    public function test_department_used_by_position_cannot_be_deleted(): void
    {
        $department = Department::factory()->create();
        Position::factory()->create(['department_id' => $department->id]);

        $this->withToken($this->hrToken)->deleteJson(self::DEPARTMENTS_URL.'/'.$department->id)
            ->assertUnprocessable()
            ->assertExactJson(['message' => DepartmentController::USED_DELETE_MESSAGE]);
    }

    public function test_is_used_shows_in_list_and_show(): void
    {
        $usedDepartment = Department::factory()->create(['name' => 'A Used']);
        $unusedDepartment = Department::factory()->create(['name' => 'B Unused']);
        Employee::factory()->create(['department_id' => $usedDepartment->id]);

        $this->withToken($this->hrToken)->getJson(self::DEPARTMENTS_URL)
            ->assertJsonPath('departments.0.is_used', true)
            ->assertJsonPath('departments.1.is_used', false);
        $this->withToken($this->hrToken)->getJson(self::DEPARTMENTS_URL.'/'.$usedDepartment->id)->assertJsonPath('department.is_used', true);
        $this->withToken($this->hrToken)->getJson(self::DEPARTMENTS_URL.'/'.$unusedDepartment->id)->assertJsonPath('department.is_used', false);
    }

    public function test_missing_department_answers_404(): void
    {
        $missingUrl = self::DEPARTMENTS_URL.'/'.self::MISSING_ID;

        $this->withToken($this->hrToken)->getJson($missingUrl)->assertNotFound();
        $this->withToken($this->hrToken)->putJson($missingUrl, ['name' => 'Valid'])->assertNotFound();
        $this->withToken($this->hrToken)->putJson($missingUrl.'/deactivate')->assertNotFound();
        $this->withToken($this->hrToken)->putJson($missingUrl.'/reactivate')->assertNotFound();
        $this->withToken($this->hrToken)->deleteJson($missingUrl)->assertNotFound();
    }
}
