<?php

namespace App\Http\Requests;

use App\Models\PayrollRun;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListPayrollRunsRequest extends FormRequest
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
            'status' => ['nullable', 'string', Rule::in(PayrollRun::STATUSES)],
            'type' => ['nullable', 'string', Rule::in(PayrollRun::TYPES)],
            'purpose' => ['nullable', 'string', Rule::in(PayrollRun::PURPOSES)],
            'pay_period_id' => ['nullable', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
