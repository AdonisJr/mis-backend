<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\EmployeeDependent;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveEmployeeDependentRequest extends FormRequest
{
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
            'last_name' => ['required', 'string', 'max:100'],
            'first_name' => ['required', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'relationship' => ['required', 'string', Rule::in(EmployeeDependent::RELATIONSHIPS)],
            'birth_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'sex' => ['required', 'string', Rule::in(Employee::SEXES)],
            'is_pwd' => ['required', 'boolean'],
        ];
    }

    /** @return array<string, mixed> the dependent columns; an optional middle name left out of the body is cleared */
    public function buildDependentAttributes(): array
    {
        return ['middle_name' => null, ...$this->validated()];
    }
}
