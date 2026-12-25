<?php

namespace App\Http\Requests;

use App\Models\BenefitEnrollment;
use App\Models\BenefitPlan;
use App\Models\Employee;
use App\Support\BenefitEligibility;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreBenefitEnrollmentRequest extends FormRequest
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
            'benefit_plan_id' => ['required', 'integer', Rule::exists('benefit_plans', 'id')->where('is_active', true)],
            'effective_date' => ['required', 'date_format:Y-m-d'],
            'member_no' => ['nullable', 'string', 'max:50'],
            'dependent_ids' => ['sometimes', 'array', 'max:20'],
            'dependent_ids.*' => ['integer', 'distinct'],
        ];
    }

    /**
     * Get the error messages for the defined validation rules.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['benefit_plan_id.exists' => BenefitEnrollment::INACTIVE_PLAN_MESSAGE];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectDateBeforeHire($validator), fn (Validator $validator) => $this->rejectForeignDependent($validator), fn (Validator $validator) => $this->rejectIneligible($validator)];
    }

    private function rejectDateBeforeHire(Validator $validator): void
    {
        $employee = Employee::find($this->route('id'));

        if ($employee?->hire_date === null || $validator->errors()->has('effective_date')) {
            return;
        }

        if ($this->input('effective_date') < $employee->hire_date->toDateString()) {
            $validator->errors()->add('effective_date', BenefitEnrollment::BEFORE_HIRE_MESSAGE);
        }
    }

    private function rejectForeignDependent(Validator $validator): void
    {
        $employee = Employee::find($this->route('id'));
        $dependentIds = $this->input('dependent_ids', []);

        if ($employee === null || $validator->errors()->hasAny(['dependent_ids', 'dependent_ids.*'])) {
            return;
        }

        if ($employee->dependents()->whereKey($dependentIds)->count() !== count($dependentIds)) {
            $validator->errors()->add('dependent_ids', BenefitEnrollment::FOREIGN_DEPENDENT_MESSAGE);
        }
    }

    private function rejectIneligible(Validator $validator): void
    {
        $employee = Employee::find($this->route('id'));

        if ($employee === null || $validator->errors()->hasAny(['benefit_plan_id', 'effective_date'])) {
            return;
        }

        $eligibility = new BenefitEligibility(BenefitPlan::findOrFail($this->input('benefit_plan_id')));
        $refusal = $eligibility->findRefusal($employee, CarbonImmutable::parse($this->input('effective_date')));

        if ($refusal !== null) {
            $validator->errors()->add('benefit_plan_id', $refusal);
        }
    }
}
