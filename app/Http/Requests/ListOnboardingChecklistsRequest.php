<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListOnboardingChecklistsRequest extends FormRequest
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_COMPLETE = 'complete';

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
            'status' => ['nullable', 'string', Rule::in([self::STATUS_PENDING, self::STATUS_COMPLETE])],
            'search' => ['nullable', 'string', 'max:255'],
        ];
    }
}
