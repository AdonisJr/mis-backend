<?php

namespace Tests\Feature;

use App\Http\Controllers\HrEmployeeLinkController;
use App\Http\Requests\CreateEmployeeLoginRequest;
use App\Models\Employee;
use App\Models\EmployeeAuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithSelfService;
use Tests\TestCase;

class HrEmployeeLoginTest extends TestCase
{
    use InteractsWithSelfService;
    use RefreshDatabase;

    private const PERSONAL_EMAIL = 'juan.personal@example.test';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTimekeeping();
    }

    private function loginUrl(Employee $employee): string
    {
        return self::HR_EMPLOYEES_URL.'/'.$employee->id.'/login';
    }

    public function test_login_defaults_to_the_personal_email_and_the_employee_role_with_an_audit_row(): void
    {
        $employee = Employee::factory()->create(['personal_email' => self::PERSONAL_EMAIL]);

        $createResponse = $this->actAsHr()->postJson($this->loginUrl($employee))->assertCreated();

        $this->assertSame(['employee', 'temporary_password'], array_keys($createResponse->json()));
        $this->assertSame(self::EMPLOYEE_KEYS, array_keys($createResponse->json('employee')));
        $this->assertSame(10, strlen($createResponse->json('temporary_password')));
        $loginUser = User::where('email', self::PERSONAL_EMAIL)->firstOrFail();
        $this->assertSame([Role::EMPLOYEE], $loginUser->roles->pluck('name')->all());
        $this->assertTrue($loginUser->must_change_password);
        $this->assertSame($loginUser->id, $employee->refresh()->user_id);
        $this->assertDatabaseHas('employee_audit_logs', ['employee_id' => $employee->id, 'action' => EmployeeAuditLog::ACTION_UPDATE]);
    }

    public function test_an_explicit_email_wins_over_the_personal_email(): void
    {
        $employee = Employee::factory()->create(['personal_email' => self::PERSONAL_EMAIL]);

        $this->actAsHr()->postJson($this->loginUrl($employee), ['email' => 'chosen@school.test'])->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'chosen@school.test']);
        $this->assertDatabaseMissing('users', ['email' => self::PERSONAL_EMAIL]);
    }

    public function test_created_login_can_sign_in_and_is_forced_to_change(): void
    {
        $employee = Employee::factory()->create(['personal_email' => self::PERSONAL_EMAIL]);
        $temporaryPassword = $this->actAsHr()->postJson($this->loginUrl($employee))->assertCreated()->json('temporary_password');

        $this->postJson('/api/mis/login', ['email' => self::PERSONAL_EMAIL, 'password' => 'wrong-password'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $loginResponse = $this->postJson('/api/mis/login', ['email' => self::PERSONAL_EMAIL, 'password' => $temporaryPassword])
            ->assertOk()
            ->assertJsonPath('user.must_change_password', true)
            ->assertJsonPath('user.roles', [Role::EMPLOYEE]);

        $this->app['auth']->forgetGuards();
        $this->withToken($loginResponse->json('token'))->getJson(self::ME_URL.'/profile')->assertForbidden()->assertExactJson(self::PASSWORD_GATE_BODY);
    }

    public function test_missing_email_is_422_and_a_roles_string_is_422_not_500(): void
    {
        $employee = Employee::factory()->create(['personal_email' => null]);

        $this->actAsHr()->postJson($this->loginUrl($employee))->assertUnprocessable()->assertJsonPath('errors.email.0', CreateEmployeeLoginRequest::NO_EMAIL_MESSAGE);
        $this->actAsHr()->postJson($this->loginUrl($employee), ['email' => 'ok@school.test', 'roles' => 'admin'])->assertUnprocessable()->assertJsonValidationErrors('roles');
        $this->actAsHr()->postJson($this->loginUrl($employee), ['email' => 'ok@school.test', 'roles' => [['nested']]])->assertUnprocessable()->assertJsonValidationErrors('roles.0');
        $this->assertSame(0, User::where('email', 'ok@school.test')->count());
    }

    public function test_taken_email_is_422(): void
    {
        User::factory()->create(['email' => self::PERSONAL_EMAIL]);
        $employee = Employee::factory()->create(['personal_email' => self::PERSONAL_EMAIL]);

        $this->actAsHr()->postJson($this->loginUrl($employee))->assertUnprocessable()->assertJsonPath('errors.email.0', 'The email has already been taken.');
        $this->assertNull($employee->refresh()->user_id);
    }

    public function test_already_linked_employee_is_422(): void
    {
        $employee = Employee::factory()->linkedTo(User::factory()->create())->create(['personal_email' => self::PERSONAL_EMAIL]);

        $this->actAsHr()->postJson($this->loginUrl($employee))->assertUnprocessable()->assertExactJson(['message' => HrEmployeeLinkController::LOGIN_EXISTS_MESSAGE]);
    }

    public function test_separated_employee_is_422(): void
    {
        $employee = Employee::factory()->separated()->create(['personal_email' => self::PERSONAL_EMAIL]);

        $this->actAsHr()->postJson($this->loginUrl($employee))->assertUnprocessable()->assertJsonPath('message', 'A separated employee cannot be edited.');
        $this->assertDatabaseMissing('users', ['email' => self::PERSONAL_EMAIL]);
    }

    public function test_hr_cannot_grant_roles_other_than_employee(): void
    {
        $employee = Employee::factory()->create(['personal_email' => self::PERSONAL_EMAIL]);

        $this->actAsHr()->postJson($this->loginUrl($employee), ['roles' => [Role::ADMIN]])
            ->assertForbidden()
            ->assertExactJson(['message' => CreateEmployeeLoginRequest::ROLE_NOT_PERMITTED_MESSAGE]);
        $this->assertDatabaseMissing('users', ['email' => self::PERSONAL_EMAIL]);
    }

    public function test_admin_can_grant_extra_roles(): void
    {
        $employee = Employee::factory()->create(['personal_email' => self::PERSONAL_EMAIL]);

        $this->actAsAdmin()->postJson($this->loginUrl($employee), ['roles' => [Role::EMPLOYEE, Role::HR]])->assertCreated();

        $this->assertEqualsCanonicalizing([Role::EMPLOYEE, Role::HR], User::where('email', self::PERSONAL_EMAIL)->firstOrFail()->roles->pluck('name')->all());
    }

    public function test_unknown_employee_is_404_and_other_roles_are_403(): void
    {
        $this->actAsHr()->postJson(self::HR_EMPLOYEES_URL.'/999999/login')->assertNotFound();
        $this->actAsUser($this->createSelfServiceUser())->postJson(self::HR_EMPLOYEES_URL.'/1/login')->assertForbidden()->assertExactJson(self::FORBIDDEN_BODY);
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->postJson(self::HR_EMPLOYEES_URL.'/1/login')->assertUnauthorized();
    }
}
