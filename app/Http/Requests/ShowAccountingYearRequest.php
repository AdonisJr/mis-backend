<?php

namespace App\Http\Requests;

use App\Models\AccountingPeriod;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ShowAccountingYearRequest extends FormRequest
{
    public const YEAR_RULES = ['required', 'integer', 'between:'.AccountingPeriod::MIN_YEAR.','.AccountingPeriod::MAX_YEAR];

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['year' => $this->input('year') ?: today()->year]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return ['year' => self::YEAR_RULES];
    }
}
