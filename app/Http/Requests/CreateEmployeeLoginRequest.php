<?php

namespace App\Http\Requests;

use App\Http\Controllers\ParentAccountController;
use App\Http\Requests\Concerns\RefusesWithMessage;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CreateEmployeeLoginRequest extends FormRequest
{
    use RefusesWithMessage;

    public const NO_EMAIL_MESSAGE = 'Enter an email. The employee record has no personal email.';

    public const ROLE_NOT_PERMITTED_MESSAGE = 'Only an admin can grant roles other than employee.';

    private ?Employee $routeEmployee = null;

    // only an admin may add roles other than employee; runs before validation, so it must never throw on raw input
    public function authorize(): bool
    {
        return ! $this->hasElevatedRole() || $this->user()->hasRole(Role::ADMIN);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'roles' => ['nullable', 'array', 'min:1'],
            'roles.*' => ['required', 'string', 'distinct', Rule::in(Role::EMPLOYEE_ROLES), Rule::exists(Role::class, 'name')],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        // an unknown employee passes validation and the controller answers 404
        if ($this->findRouteEmployee() === null) {
            return [];
        }

        return [
            fn (Validator $validator) => $this->rejectMissingEmail($validator),
            fn (Validator $validator) => $this->rejectTakenEmail($validator),
        ];
    }

    public function resolveEmail(): ?string
    {
        return $this->input('email') ?? $this->findRouteEmployee()?->personal_email;
    }

    /** @return array{name: string, email: string|null, password: string} */
    public function buildLoginAttributes(string $temporaryPassword): array
    {
        $employee = $this->findRouteEmployee();

        return ['name' => $employee->first_name.' '.$employee->last_name, 'email' => $this->resolveEmail(), 'password' => $temporaryPassword];
    }

    /** @return list<string> */
    public function resolveRoleNames(): array
    {
        return $this->input('roles') ?? [Role::EMPLOYEE];
    }

    protected function resolveNotPermittedMessage(): string
    {
        return self::ROLE_NOT_PERMITTED_MESSAGE;
    }

    private function hasElevatedRole(): bool
    {
        $roleNames = $this->input('roles');

        // a non-array, null, nested or non-string value is not elevated, and the roles rules answer 422
        return is_array($roleNames) && collect($roleNames)->contains(fn ($roleName) => is_string($roleName) && $roleName !== Role::EMPLOYEE);
    }

    private function findRouteEmployee(): ?Employee
    {
        return $this->routeEmployee ??= Employee::find($this->route('id'));
    }

    private function rejectMissingEmail(Validator $validator): void
    {
        if ($validator->errors()->has('email') || $this->resolveEmail() !== null) {
            return;
        }

        $validator->errors()->add('email', self::NO_EMAIL_MESSAGE);
    }

    private function rejectTakenEmail(Validator $validator): void
    {
        $email = $this->resolveEmail();

        if ($validator->errors()->has('email') || $email === null || ! User::where('email', $email)->exists()) {
            return;
        }

        $validator->errors()->add('email', ParentAccountController::EMAIL_TAKEN_MESSAGE);
    }
}
