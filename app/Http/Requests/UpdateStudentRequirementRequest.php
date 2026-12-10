<?php

namespace App\Http\Requests;

use App\Models\StudentRequirement;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStudentRequirementRequest extends FormRequest
{
    public const WAIVE_REMARK_MESSAGE = 'A remark is required to waive a requirement.';

    public const DATE_REQUIRED_MESSAGE = 'The date submitted is required when the requirement is submitted.';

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
            'status' => ['required', 'string', Rule::in(StudentRequirement::STATUSES)],
            'date_submitted' => ['nullable', 'required_if:status,'.StudentRequirement::STATUS_SUBMITTED, 'date_format:Y-m-d', 'before_or_equal:today'],
            'remarks' => ['nullable', 'required_if:status,'.StudentRequirement::STATUS_WAIVED, 'string', 'max:1000'],
            'is_original' => ['required', 'boolean'],
        ];
    }

    /**
     * Get the custom validation messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'remarks.required_if' => self::WAIVE_REMARK_MESSAGE,
            'date_submitted.required_if' => self::DATE_REQUIRED_MESSAGE,
        ];
    }
}
