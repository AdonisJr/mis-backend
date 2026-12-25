<?php

namespace App\Http\Requests;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Position;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreJobOpeningRequest extends FormRequest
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
            'position_id' => ['bail', 'required', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists(Position::class, 'id')->where(fn (QueryBuilder $query) => $this->buildCatalogScope($query, 'position_id'))],
            'department_id' => ['bail', 'nullable', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists(Department::class, 'id')->where(fn (QueryBuilder $query) => $this->buildCatalogScope($query, 'department_id'))],
            'slots' => ['required', 'integer', 'between:1,999'],
            'employment_type' => ['required', 'string', Rule::in(Employee::EMPLOYMENT_TYPES)],
            'description' => ['nullable', 'string', 'max:5000'],
            'qualifications' => ['nullable', 'string', 'max:5000'],
            'requires_demo_teaching' => ['sometimes', 'boolean'],
        ];
    }

    // an active catalog row only; an update also keeps the row the opening already holds
    protected function buildCatalogScope(QueryBuilder $catalogQuery, string $column): void
    {
        $catalogQuery->where('is_active', true);
    }
}
