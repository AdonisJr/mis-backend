<?php

namespace App\Http\Requests;

use App\Models\Applicant;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveApplicantRequest extends FormRequest
{
    private const OPTIONAL_COLUMNS = ['middle_name', 'birth_date', 'contact', 'email', 'address'];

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
            'last_name' => ['required', 'string', 'max:100'],
            'first_name' => ['required', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'birth_date' => ['nullable', 'date_format:Y-m-d', 'before:today'],
            'contact' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
            'source' => ['required', 'string', Rule::in(Applicant::SOURCES)],
            'resume' => ['nullable', ...StoreEmployeeDocumentRequest::FILE_RULES],
        ];
    }

    /**
     * @return array<string, mixed> the applicant columns; an optional column left out of the body is cleared
     */
    public function buildApplicantAttributes(): array
    {
        $validatedFields = $this->validated();
        $applicantAttributes = [
            'last_name' => $validatedFields['last_name'],
            'first_name' => $validatedFields['first_name'],
            'source' => $validatedFields['source'],
        ];

        foreach (self::OPTIONAL_COLUMNS as $column) {
            $applicantAttributes[$column] = $validatedFields[$column] ?? null;
        }

        return $applicantAttributes;
    }
}
