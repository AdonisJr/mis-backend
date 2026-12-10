<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UploadStudentRequirementFileRequest extends FormRequest
{
    public const MAX_KILOBYTES = 5120;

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
            // mimes checks the content type and extensions checks the name, so a renamed file fails one of them
            'file' => ['required', 'file', 'mimes:pdf,jpg,png', 'extensions:pdf,jpg,jpeg,png', 'max:'.self::MAX_KILOBYTES],
        ];
    }
}
