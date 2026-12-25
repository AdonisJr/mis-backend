<?php

namespace App\Http\Requests;

use App\Models\BenefitPlanRate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreBenefitPlanRateRequest extends FormRequest
{
    private const MAX_PREMIUM = '999999.99';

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
            ...self::listRateRules(''),
        ];
    }

    /** @return array<string, list<string>> the rules of one rate row, shared with the create plan request */
    public static function listRateRules(string $prefix): array
    {
        $premiumRules = ['required', 'numeric', 'between:0,'.self::MAX_PREMIUM, 'decimal:0,2'];
        $percentRules = ['required', 'numeric', 'between:0,100', 'decimal:0,2'];

        return [
            $prefix.'effective_from' => ['required', 'date_format:Y-m-d'],
            $prefix.'member_premium' => $premiumRules,
            $prefix.'dependent_premium' => $premiumRules,
            $prefix.'employer_share_percent' => $percentRules,
            $prefix.'employee_share_percent' => $percentRules,
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectShareTotal($validator), fn (Validator $validator) => $this->rejectDuplicateDate($validator)];
    }

    private function rejectShareTotal(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['employer_share_percent', 'employee_share_percent'])) {
            return;
        }

        if (! BenefitPlanRate::hasValidShareTotal((string) $this->input('employer_share_percent'), (string) $this->input('employee_share_percent'))) {
            $validator->errors()->add('employee_share_percent', BenefitPlanRate::SHARE_TOTAL_MESSAGE);
        }
    }

    private function rejectDuplicateDate(Validator $validator): void
    {
        if ($validator->errors()->has('effective_from')) {
            return;
        }

        $isTaken = BenefitPlanRate::where('benefit_plan_id', $this->route('id'))->whereDate('effective_from', $this->input('effective_from'))->exists();

        if ($isTaken) {
            $validator->errors()->add('effective_from', BenefitPlanRate::DUPLICATE_DATE_MESSAGE);
        }
    }
}
