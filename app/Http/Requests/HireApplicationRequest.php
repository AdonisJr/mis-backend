<?php

namespace App\Http\Requests;

use App\Models\Department;
use App\Models\Employee;
use App\Models\JobOpening;
use App\Models\OnboardingChecklistTemplate;
use App\Models\Position;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class HireApplicationRequest extends FormRequest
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
            'hire_date' => ['required', 'date_format:Y-m-d'],
            'position_id' => ['bail', 'required', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists(Position::class, 'id')->where(fn (QueryBuilder $query) => $this->buildPositionScope($query))],
            'department_id' => ['bail', 'nullable', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists(Department::class, 'id')->where('is_active', true)],
            'employment_type' => ['required', 'string', Rule::in(Employee::EMPLOYMENT_TYPES)],
            'pay_basis' => ['required', 'string', Rule::in(Employee::PAY_BASES)],
            'rate' => ['bail', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.StoreJournalEntryRequest::AMOUNT_MAX],
            'onboarding_template_id' => ['bail', 'nullable', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists(OnboardingChecklistTemplate::class, 'id')],
        ];
    }

    // an active position, or the opening's own position even when it was deactivated since
    private function buildPositionScope(QueryBuilder $positionQuery): void
    {
        $openingPositionId = JobOpening::whereHas('applications', fn ($applicationQuery) => $applicationQuery->whereKey($this->route('id')))->value('position_id');

        $positionQuery->where(fn ($scope) => $scope->where('is_active', true)->orWhere('id', $openingPositionId));
    }
}
