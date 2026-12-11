<?php

namespace App\Http\Requests;

use App\Models\HrDocumentType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEmployeeDocumentRequest extends FormRequest
{
    public const MAX_KILOBYTES = 5120;

    // mimes checks the content type and extensions checks the name, so a renamed file fails one of them
    public const FILE_RULES = ['file', 'mimes:pdf,jpg,png', 'extensions:pdf,jpg,jpeg,png', 'max:'.self::MAX_KILOBYTES];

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
            'hr_document_type_id' => ['bail', 'required', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists(HrDocumentType::class, 'id')->where(fn (QueryBuilder $query) => $this->buildTypeScope($query))],
            'issue_date' => ['nullable', 'date_format:Y-m-d'],
            'expiry_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issue_date'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'file' => [$this->buildFilePresence(), ...self::FILE_RULES],
        ];
    }

    /**
     * @return array<string, mixed> the metadata columns; an optional column left out of the body is cleared
     */
    public function buildDocumentAttributes(): array
    {
        $validatedFields = $this->validated();

        return [
            'hr_document_type_id' => $validatedFields['hr_document_type_id'],
            'issue_date' => $validatedFields['issue_date'] ?? null,
            'expiry_date' => $validatedFields['expiry_date'] ?? null,
            'remarks' => $validatedFields['remarks'] ?? null,
        ];
    }

    protected function buildFilePresence(): string
    {
        return 'required';
    }

    protected function buildTypeScope(QueryBuilder $typeQuery): void
    {
        $typeQuery->where('is_active', true);
    }
}
