<?php

namespace App\Http\Requests;

use App\Models\EmploymentContract;
use App\Models\Position;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEmploymentContractRequest extends FormRequest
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
            'contract_type' => ['required', 'string', Rule::in(EmploymentContract::TYPES)],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'position_id' => ['bail', 'nullable', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists(Position::class, 'id')->where(fn (QueryBuilder $query) => $this->buildPositionScope($query))],
            'rate_at_signing' => ['bail', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.StoreJournalEntryRequest::AMOUNT_MAX],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'file' => [$this->buildFilePresence(), ...StoreEmployeeDocumentRequest::FILE_RULES],
        ];
    }

    /**
     * @return array<string, mixed> the contract columns; an optional column left out of the body is cleared
     */
    public function buildContractAttributes(): array
    {
        $validatedFields = $this->validated();

        return [
            'contract_type' => $validatedFields['contract_type'],
            'start_date' => $validatedFields['start_date'],
            'end_date' => $validatedFields['end_date'] ?? null,
            'position_id' => $validatedFields['position_id'] ?? null,
            'rate_at_signing' => $validatedFields['rate_at_signing'],
            'remarks' => $validatedFields['remarks'] ?? null,
        ];
    }

    protected function buildFilePresence(): string
    {
        return 'required';
    }

    protected function buildPositionScope(QueryBuilder $positionQuery): void
    {
        $positionQuery->where('is_active', true);
    }
}
