<?php

namespace App\Http\Requests;

use App\Models\BenefitPlanRate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

class StoreBenefitPlanRequest extends UpdateBenefitPlanRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'rate' => ['required', 'array'],
            ...StoreBenefitPlanRateRequest::listRateRules('rate.'),
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [...parent::after(), fn (Validator $validator) => $this->rejectShareTotal($validator)];
    }

    private function rejectShareTotal(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['rate', 'rate.employer_share_percent', 'rate.employee_share_percent'])) {
            return;
        }

        if (! BenefitPlanRate::hasValidShareTotal((string) $this->input('rate.employer_share_percent'), (string) $this->input('rate.employee_share_percent'))) {
            $validator->errors()->add('rate.employee_share_percent', BenefitPlanRate::SHARE_TOTAL_MESSAGE);
        }
    }
}
