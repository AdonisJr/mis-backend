<?php

namespace App\Http\Requests;

use App\Models\Department;
use App\Models\Employee;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreDepartmentRequest extends FormRequest
{
    public const NAME_TAKEN_MESSAGE = 'The name has already been taken.';

    public const CODE_TAKEN_MESSAGE = 'The code has already been taken.';

    public const HEAD_SEPARATED_MESSAGE = 'A separated employee cannot head a department.';

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'code' => ['nullable', 'string', 'max:20'],
            'head_employee_id' => StoreSectionRequest::buildIdRules('nullable', Employee::class),
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectTakenName($validator),
            fn (Validator $validator) => $this->rejectTakenCode($validator),
            fn (Validator $validator) => $this->rejectSeparatedHead($validator),
        ];
    }

    /**
     * @return array<string, mixed> the department columns; an optional column left out of the body is cleared
     */
    public function buildDepartmentAttributes(): array
    {
        $validatedFields = $this->validated();

        return [
            'name' => $validatedFields['name'],
            'code' => $validatedFields['code'] ?? null,
            'head_employee_id' => $validatedFields['head_employee_id'] ?? null,
        ];
    }

    protected function prepareForValidation(): void
    {
        $departmentCode = $this->input('code');

        if (! is_string($departmentCode)) {
            return;
        }

        // stored upper-case, so a case-insensitive uniqueness check needs no special index
        $this->merge(['code' => mb_strtoupper(trim($departmentCode))]);
    }

    /** @return Builder<Department> */
    protected function buildSameNameQuery(): Builder
    {
        return Department::query()->withSameName($this->input('name'));
    }

    /** @return Builder<Department> */
    protected function buildSameCodeQuery(): Builder
    {
        return Department::query()->withSameCode($this->input('code'));
    }

    private function rejectTakenName(Validator $validator): void
    {
        if ($validator->errors()->has('name') || ! $this->buildSameNameQuery()->exists()) {
            return;
        }

        $validator->errors()->add('name', self::NAME_TAKEN_MESSAGE);
    }

    private function rejectTakenCode(Validator $validator): void
    {
        if ($validator->errors()->has('code') || ! is_string($this->input('code')) || ! $this->buildSameCodeQuery()->exists()) {
            return;
        }

        $validator->errors()->add('code', self::CODE_TAKEN_MESSAGE);
    }

    private function rejectSeparatedHead(Validator $validator): void
    {
        if ($validator->errors()->has('head_employee_id') || $this->input('head_employee_id') === null) {
            return;
        }

        if (Employee::whereKey($this->input('head_employee_id'))->where('employment_status', Employee::STATUS_SEPARATED)->exists()) {
            $validator->errors()->add('head_employee_id', self::HEAD_SEPARATED_MESSAGE);
        }
    }
}
