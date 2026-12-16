<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CarryOverLeaveRequest extends FormRequest
{
    public const YEAR_NOT_ENDED_MESSAGE = 'Carry-over runs only for a year that has ended.';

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
            'from_year' => ['bail', 'required', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, 'between:'.ListLeaveBalancesRequest::YEAR_MIN.','.ListLeaveBalancesRequest::YEAR_MAX],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectYearNotEnded($validator),
        ];
    }

    private function rejectYearNotEnded(Validator $validator): void
    {
        if ($validator->errors()->has('from_year') || (int) $this->input('from_year') < CarbonImmutable::today()->year) {
            return;
        }

        $validator->errors()->add('from_year', self::YEAR_NOT_ENDED_MESSAGE);
    }
}
