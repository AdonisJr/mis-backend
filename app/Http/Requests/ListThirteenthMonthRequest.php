<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ListThirteenthMonthRequest extends FormRequest
{
    public const YEAR_RULES = ['bail', 'required', 'integer', 'between:2000,2100'];

    public const PERCENT_RULES = ['bail', 'nullable', 'integer', 'between:1,99'];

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
            'year' => self::YEAR_RULES,
            'percent' => self::PERCENT_RULES,
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
