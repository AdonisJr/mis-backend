<?php

namespace Tests\Feature;

use App\Http\Controllers\HrEmployeeController;
use App\Http\Requests\StoreHrEmployeeRequest;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\EmployeeDocument;
use App\Models\EmployeeRateChange;
use App\Models\EmploymentContract;
use App\Models\Position;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\InteractsWithHr;
use Tests\TestCase;

class HrEmployeeCrudTest extends TestCase
{
    use InteractsWithHr;
    use RefreshDatabase;

    private string $hrToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hrToken = $this->createHrToken();
    }

    public function test_default_list_hides_separated_employees_and_returns_row_keys(): void
    {
        Employee::factory()->create(['last_name' => 'Active']);
        Employee::factory()->onLeave()->create(['last_name' => 'Leave']);
        Employee::factory()->separated()->create(['last_name' => 'Gone']);

        $listResponse = $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL)->assertOk()->assertJsonPath('meta.total', 2);

        $this->assertSame(self::ROW_KEYS, array_keys($listResponse->json('employees.0')));
        $this->assertSame(['Active', 'Leave'], $listResponse->json('employees.*.last_name'));
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'?status=separated')->assertJsonPath('meta.total', 1)->assertJsonPath('employees.0.last_name', 'Gone');
    }

    public function test_list_filters_and_paginates(): void
    {
        $department = Department::factory()->create();
        $position = Position::factory()->create();
        Employee::factory()->count(17)->create(['department_id' => $department->id]);
        Employee::factory()->count(3)->create(['position_id' => $position->id, 'employment_type' => 'contractual']);
        Employee::factory()->create(['last_name' => 'Searchable', 'first_name' => 'Zed', 'employee_no' => 'FEMP-9999']);

        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL)
            ->assertJsonCount(15, 'employees')
            ->assertJsonPath('meta.total', 21)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 15);
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'?page=2')->assertJsonCount(6, 'employees');
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'?department_id='.$department->id)->assertJsonPath('meta.total', 17);
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'?position_id='.$position->id)->assertJsonPath('meta.total', 3);
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'?employment_type=contractual')->assertJsonPath('meta.total', 3);
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'?search=zed searchable')->assertJsonPath('meta.total', 1);
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'?search=femp-9999')->assertJsonPath('meta.total', 1);
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'?status=bogus')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'?employment_type=bogus')->assertUnprocessable()->assertJsonValidationErrors('employment_type');
    }

    public function test_show_returns_the_exact_38_keys(): void
    {
        $department = Department::factory()->create();
        $employee = Employee::factory()->withPayProfile()->create(['department_id' => $department->id]);

        $showResponse = $this->withToken($this->hrToken)->getJson(self::HR_EMPLOYEES_URL.'/'.$employee->id)->assertOk();

        $this->assertCount(38, self::EMPLOYEE_KEYS);
        $this->assertSame(self::EMPLOYEE_KEYS, array_keys($showResponse->json('employee')));
        $showResponse->assertJsonPath('employee.department', ['id' => $department->id, 'name' => $department->name])
            ->assertJsonPath('employee.current_rate', null)
            ->assertJsonPath('employee.user', null);
    }

    public function test_create_returns_201_and_allocates_gapless_numbers(): void
    {
        $firstResponse = $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload())
            ->assertCreated()
            ->assertJsonPath('employee.employee_no', 'EMP-0001')
            ->assertJsonPath('employee.employment_status', Employee::STATUS_ACTIVE)
            ->assertJsonPath('employee.last_name', 'Dela Cruz');
        $this->assertSame(self::EMPLOYEE_KEYS, array_keys($firstResponse->json('employee')));
        $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload(['last_name' => 'Reyes']))
            ->assertCreated()
            ->assertJsonPath('employee.employee_no', 'EMP-0002');
        $this->assertSame(2, (int) DB::table('receipt_counters')->where('series', 'employee')->value('last_number'));
    }

    public function test_create_rejects_invalid_fields(): void
    {
        $invalidCases = [
            'missing last name' => [['last_name' => null], 'last_name'],
            'long first name' => [['first_name' => str_repeat('a', 101)], 'first_name'],
            'bad sex' => [['sex' => 'other'], 'sex'],
            'future birth date' => [['birth_date' => now()->addDay()->toDateString()], 'birth_date'],
            'missing hire date' => [['hire_date' => null], 'hire_date'],
            'regularization before hire' => [['regularization_date' => '2019-12-31'], 'regularization_date'],
            'bad employment type' => [['employment_type' => 'volunteer'], 'employment_type'],
            'bad email' => [['personal_email' => 'not-an-email'], 'personal_email'],
            'tin of 10 digits' => [['tin' => '1234567890'], 'tin'],
            'sss of 9 digits' => [['sss_no' => '123456789'], 'sss_no'],
            'philhealth with letters' => [['philhealth_no' => '12-34567890A-2'], 'philhealth_no'],
            'pagibig of 11 digits' => [['pagibig_mid' => '12345678901'], 'pagibig_mid'],
            'bank account of 5 digits' => [['bank_account_no' => '12345'], 'bank_account_no'],
            'bank payment without account' => [['bank_account_no' => null], 'bank_account_no'],
            'unknown department' => [['department_id' => 9999], 'department_id'],
            'inactive position' => [['position_id' => Position::factory()->inactive()->create()->id], 'position_id'],
        ];

        $this->assertCount(16, $invalidCases);

        foreach ($invalidCases as [$overrides, $errorField]) {
            $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload($overrides))->assertUnprocessable()->assertJsonValidationErrors($errorField);
        }

        $this->assertSame(0, Employee::count());
    }

    public function test_failed_create_does_not_consume_a_number(): void
    {
        $staffUser = User::factory()->registrar()->create();
        Employee::factory()->linkedTo($staffUser)->create();

        $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload(['user_id' => $staffUser->id]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.user_id.0', StoreHrEmployeeRequest::USER_LINKED_MESSAGE);
        $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload())->assertCreated()->assertJsonPath('employee.employee_no', 'EMP-0001');
    }

    public function test_update_replaces_fields_and_sets_on_leave(): void
    {
        $department = Department::factory()->create();
        $employee = Employee::factory()->withSensitiveIds()->create(['address' => 'Old address']);

        $this->withToken($this->hrToken)
            ->putJson(self::HR_EMPLOYEES_URL.'/'.$employee->id, $this->buildUpdatePayload(['last_name' => 'Reyes', 'employment_status' => 'on_leave', 'department_id' => $department->id, 'address' => null]))
            ->assertOk()
            ->assertJsonPath('employee.last_name', 'Reyes')
            ->assertJsonPath('employee.employment_status', 'on_leave')
            ->assertJsonPath('employee.department.id', $department->id)
            ->assertJsonPath('employee.address', null)
            ->assertJsonPath('employee.employee_no', $employee->employee_no);
        $this->assertSame('Reyes', $employee->fresh()->last_name);
    }

    public function test_update_cannot_set_the_separated_status(): void
    {
        $employee = Employee::factory()->create();

        $this->withToken($this->hrToken)->putJson(self::HR_EMPLOYEES_URL.'/'.$employee->id, $this->buildUpdatePayload(['employment_status' => 'separated']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employment_status');
        $this->withToken($this->hrToken)->putJson(self::HR_EMPLOYEES_URL.'/'.$employee->id, $this->buildEmployeePayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employment_status');
        $this->assertSame(Employee::STATUS_ACTIVE, $employee->fresh()->employment_status);
    }

    public function test_update_of_a_separated_employee_is_refused(): void
    {
        $employee = Employee::factory()->separated()->create();

        $this->withToken($this->hrToken)->putJson(self::HR_EMPLOYEES_URL.'/'.$employee->id, $this->buildUpdatePayload(['last_name' => 'Changed']))
            ->assertUnprocessable()
            ->assertExactJson(['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE]);
        $this->assertNotSame('Changed', $employee->fresh()->last_name);
    }

    public function test_create_with_user_id_links_the_login(): void
    {
        $staffUser = User::factory()->registrar()->create();

        $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload(['user_id' => $staffUser->id]))
            ->assertCreated()
            ->assertJsonPath('employee.user', ['id' => $staffUser->id, 'name' => $staffUser->name, 'email' => $staffUser->email]);
        $this->assertSame('EMP-0001', $staffUser->employee->employee_no);
    }

    public function test_user_id_unique_index_rejects_a_second_link(): void
    {
        $staffUser = User::factory()->registrar()->create();
        Employee::factory()->linkedTo($staffUser)->create();
        $secondEmployee = Employee::factory()->create();

        $this->expectException(QueryException::class);

        DB::table('employees')->where('id', $secondEmployee->id)->update(['user_id' => $staffUser->id]);
    }

    public function test_delete_without_history_returns_204_and_keeps_audit_rows(): void
    {
        $createdId = $this->withToken($this->hrToken)->postJson(self::HR_EMPLOYEES_URL, $this->buildEmployeePayload())->json('employee.id');

        $this->withToken($this->hrToken)->deleteJson(self::HR_EMPLOYEES_URL.'/'.$createdId)->assertNoContent();

        $this->assertNull(Employee::find($createdId));
        $this->assertSame(1, EmployeeAuditLog::whereNull('employee_id')->where('action', EmployeeAuditLog::ACTION_CREATE)->count());
    }

    public function test_delete_with_history_is_refused(): void
    {
        $historyRecords = [
            fn (Employee $employee) => EmployeeRateChange::create(['employee_id' => $employee->id, 'pay_basis' => 'monthly', 'rate' => '100.00', 'effective_date' => '2024-01-01', 'reason' => 'Hire', 'recorded_by_user_id' => User::factory()->create()->id]),
            fn (Employee $employee) => EmployeeDocument::factory()->create(['employee_id' => $employee->id]),
            fn (Employee $employee) => EmploymentContract::factory()->create(['employee_id' => $employee->id]),
        ];

        foreach ($historyRecords as $createHistory) {
            $employee = Employee::factory()->create();
            $createHistory($employee);

            $this->withToken($this->hrToken)->deleteJson(self::HR_EMPLOYEES_URL.'/'.$employee->id)
                ->assertUnprocessable()
                ->assertExactJson(['message' => HrEmployeeController::HAS_HISTORY_MESSAGE]);
            $this->assertModelExists($employee);
        }
    }

    public function test_delete_of_a_separated_employee_is_refused(): void
    {
        $employee = Employee::factory()->separated()->create();

        $this->withToken($this->hrToken)->deleteJson(self::HR_EMPLOYEES_URL.'/'.$employee->id)
            ->assertUnprocessable()
            ->assertExactJson(['message' => HrEmployeeController::SEPARATED_DELETE_MESSAGE]);
    }

    public function test_link_and_unlink_a_login(): void
    {
        $staffUser = User::factory()->cashier()->create();
        $employee = Employee::factory()->create();

        $this->withToken($this->hrToken)->putJson(self::HR_EMPLOYEES_URL.'/'.$employee->id.'/user', ['user_id' => $staffUser->id])
            ->assertOk()
            ->assertJsonPath('employee.user.id', $staffUser->id);
        $this->assertSame($employee->id, $staffUser->fresh()->employee->id);
        $this->withToken($this->hrToken)->putJson(self::HR_EMPLOYEES_URL.'/'.$employee->id.'/user', ['user_id' => $staffUser->id])->assertOk();
        $this->withToken($this->hrToken)->deleteJson(self::HR_EMPLOYEES_URL.'/'.$employee->id.'/user')
            ->assertOk()
            ->assertJsonPath('employee.user', null);
        $this->assertNull($staffUser->fresh()->employee);
        $separatedEmployee = Employee::factory()->separated()->create();
        $this->withToken($this->hrToken)->putJson(self::HR_EMPLOYEES_URL.'/'.$separatedEmployee->id.'/user', ['user_id' => $staffUser->id])
            ->assertUnprocessable()
            ->assertExactJson(['message' => HrEmployeeController::SEPARATED_EDIT_MESSAGE]);
    }

    public function test_link_refuses_a_student_login_and_an_already_linked_login(): void
    {
        $studentUser = User::factory()->studentAccount()->create();
        $linkedUser = User::factory()->registrar()->create();
        Employee::factory()->linkedTo($linkedUser)->create();
        $employee = Employee::factory()->create();
        $linkUrl = self::HR_EMPLOYEES_URL.'/'.$employee->id.'/user';

        $this->withToken($this->hrToken)->putJson($linkUrl, ['user_id' => $studentUser->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.user_id.0', StoreHrEmployeeRequest::USER_NOT_STAFF_MESSAGE);
        $this->withToken($this->hrToken)->putJson($linkUrl, ['user_id' => $linkedUser->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.user_id.0', StoreHrEmployeeRequest::USER_LINKED_MESSAGE);
        $this->withToken($this->hrToken)->putJson($linkUrl, ['user_id' => 9999])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->withToken($this->hrToken)->putJson($linkUrl, [])->assertUnprocessable()->assertJsonValidationErrors('user_id');
    }

    public function test_linkable_users_lists_only_unlinked_active_staff(): void
    {
        $zoeUser = User::factory()->registrar()->create(['name' => 'Zoe Staff', 'email' => 'zoe@school.test']);
        $amyUser = User::factory()->cashier()->create(['name' => 'Amy Staff', 'email' => 'amy@school.test']);
        User::factory()->registrar()->create(['is_active' => false]);
        User::factory()->studentAccount()->create();
        Employee::factory()->linkedTo(User::factory()->registrar()->create())->create();

        $listResponse = $this->withToken($this->hrToken)->getJson(self::LINKABLE_USERS_URL)->assertOk();

        $listedIds = $listResponse->json('users.*.id');
        $this->assertCount(3, $listedIds);
        $this->assertLessThan(array_search($zoeUser->id, $listedIds), array_search($amyUser->id, $listedIds));
        $this->assertSame(['id', 'name', 'email'], array_keys($listResponse->json('users.0')));
        $this->assertContains($zoeUser->id, $listResponse->json('users.*.id'));
        $this->assertContains($amyUser->id, $listResponse->json('users.*.id'));
        $this->withToken($this->hrToken)->getJson(self::LINKABLE_USERS_URL.'?search=amy')->assertJsonCount(1, 'users')->assertJsonPath('users.0.id', $amyUser->id);
    }

    public function test_missing_employee_answers_404(): void
    {
        $missingUrl = self::HR_EMPLOYEES_URL.'/'.self::MISSING_ID;

        $this->withToken($this->hrToken)->getJson($missingUrl)->assertNotFound();
        $this->withToken($this->hrToken)->putJson($missingUrl, $this->buildUpdatePayload())->assertNotFound();
        $this->withToken($this->hrToken)->deleteJson($missingUrl)->assertNotFound();
        $this->withToken($this->hrToken)->deleteJson($missingUrl.'/user')->assertNotFound();
    }
}
