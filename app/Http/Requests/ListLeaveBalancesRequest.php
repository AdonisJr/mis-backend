<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ListLeaveBalancesRequest extends FormRequest
{
    public const YEAR_MIN = 2000;

    public const YEAR_MAX = 2100;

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
            'year' => self::buildYearRules(),
            'employee_id' => ['nullable', 'integer'],
            'leave_type_id' => ['nullable', 'integer'],
            'department_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return list<string> */
    public static function buildYearRules(): array
    {
        return ['bail', 'nullable', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, 'between:'.self::YEAR_MIN.','.self::YEAR_MAX];
    }

    // the leave year is the calendar year in Manila
    public function resolveYear(): int
    {
        return (int) ($this->validated('year') ?? CarbonImmutable::today()->year);
    }
}
