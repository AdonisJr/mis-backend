<?php

namespace App\Http\Requests;

use App\Models\BenefitPlan;
use App\Models\Employee;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateBenefitPlanRequest extends FormRequest
{
    public const MAX_SERVICE_MONTHS = 120;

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
            'type' => ['required', 'string', Rule::in(BenefitPlan::TYPES)],
            'provider' => ['required', 'string', 'max:150'],
            'name' => ['required', 'string', 'max:150'],
            'coverage_period' => ['nullable', 'string', 'max:100'],
            'eligible_employment_types' => ['required', 'array', 'min:1', 'max:'.count(Employee::EMPLOYMENT_TYPES)],
            'eligible_employment_types.*' => ['required', 'string', 'distinct', Rule::in(Employee::EMPLOYMENT_TYPES)],
            'min_service_months' => ['required', 'integer', 'between:0,'.self::MAX_SERVICE_MONTHS],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectTakenName($validator)];
    }

    /** @return array<string, mixed> the plan columns, without the first rate */
    public function buildPlanAttributes(): array
    {
        $planFields = ['coverage_period' => null, ...$this->safe()->except('rate')];

        return [...$planFields, 'eligible_employment_types' => array_values($planFields['eligible_employment_types']), 'min_service_months' => (int) $planFields['min_service_months']];
    }

    private function rejectTakenName(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['provider', 'name'])) {
            return;
        }

        $isTaken = BenefitPlan::withSameProvider((string) $this->input('provider'))
            ->withSameName((string) $this->input('name'))
            ->when($this->route('id') !== null, fn ($query) => $query->whereKeyNot($this->route('id')))
            ->exists();

        if ($isTaken) {
            $validator->errors()->add('name', BenefitPlan::NAME_TAKEN_MESSAGE);
        }
    }
}
