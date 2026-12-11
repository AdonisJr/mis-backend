<?php

namespace App\Http\Requests;

use App\Models\StatutoryTableVersion;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListStatutoryTableVersionsRequest extends FormRequest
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
            'agency' => ['nullable', 'string', Rule::in(StatutoryTableVersion::AGENCIES)],
            'status' => ['nullable', 'string', Rule::in(StatutoryTableVersion::STATUSES)],
        ];
    }
}
