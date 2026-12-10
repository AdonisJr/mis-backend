<?php

namespace App\Http\Requests;

use App\Models\AccountingPeriod;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class CloseAccountingPeriodRequest extends FormRequest
{
    public const MONTH_RULES = ['required', 'integer', 'between:1,'.AccountingPeriod::MONTHS_PER_YEAR];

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
            'year' => ShowAccountingYearRequest::YEAR_RULES,
            'month' => self::MONTH_RULES,
            'acknowledge_warnings' => ['nullable', 'boolean'],
        ];
    }
}
