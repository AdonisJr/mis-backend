<?php

namespace App\Http\Requests;

use App\Models\Employee;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class SeparateHrEmployeeRequest extends FormRequest
{
    public const HIRE_DATE_REQUIRED_MESSAGE = 'Set the hire date first.';

    public const BEFORE_HIRE_MESSAGE = 'The separation date must be on or after the hire date.';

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
            'separation_date' => ['required', 'date_format:Y-m-d'],
            'separation_reason' => ['required', 'string', 'max:500'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectDateBeforeHire($validator)];
    }

    // resolved here, not in rules(), so an id that does not exist still validates first and answers 404 afterwards
    private function rejectDateBeforeHire(Validator $validator): void
    {
        $employee = Employee::find($this->route('id'));

        if ($employee === null || $validator->errors()->has('separation_date')) {
            return;
        }

        if ($employee->hire_date === null) {
            $validator->errors()->add('separation_date', self::HIRE_DATE_REQUIRED_MESSAGE);

            return;
        }

        if ($this->input('separation_date') < $employee->hire_date->toDateString()) {
            $validator->errors()->add('separation_date', self::BEFORE_HIRE_MESSAGE);
        }
    }
}
