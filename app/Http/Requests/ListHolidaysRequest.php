<?php

namespace App\Http\Requests;

use App\Models\Holiday;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListHolidaysRequest extends FormRequest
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
            'year' => ['nullable', 'integer', 'between:'.GeneratePayPeriodsRequest::YEAR_MIN.','.GeneratePayPeriodsRequest::YEAR_MAX],
            'type' => ['nullable', 'string', Rule::in(Holiday::TYPES)],
        ];
    }

    public function resolveYear(): int
    {
        return $this->filled('year') ? (int) $this->validated('year') : today()->year;
    }
}
