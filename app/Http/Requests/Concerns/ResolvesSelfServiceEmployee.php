<?php

namespace App\Http\Requests\Concerns;

use App\Models\Employee;

trait ResolvesSelfServiceEmployee
{
    use RefusesWithMessage;

    public const NO_EMPLOYEE_MESSAGE = 'No HR record is linked to your login. Ask HR to link one.';

    private ?Employee $ownEmployee = null;

    // 403 before 422: authorize runs ahead of the rules
    public function authorize(): bool
    {
        return $this->user()->employee()->exists();
    }

    public function findOwnEmployee(): Employee
    {
        return $this->ownEmployee ??= $this->user()->employee()->firstOrFail();
    }

    // overwrites any client value, so the HR store requests cannot be pointed at another employee
    protected function prepareForValidation(): void
    {
        $this->merge(['employee_id' => $this->user()->employee()->value('id')]);
    }

    protected function resolveNotPermittedMessage(): string
    {
        return self::NO_EMPLOYEE_MESSAGE;
    }
}
