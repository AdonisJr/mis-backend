<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class ShowBir2316Request extends ShowGovernmentYearReportRequest
{
    public const EMPLOYEE_MAX = 500;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'employee_ids' => ['bail', 'nullable', 'array', 'min:1', 'max:'.self::EMPLOYEE_MAX],
            'employee_ids.*' => ['bail', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, 'distinct', Rule::exists('employees', 'id')],
        ];
    }
}
