<?php

namespace App\Http\Requests;

use App\Models\PayPeriod;
use App\Models\PayrollRun;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePayrollRunRequest extends FormRequest
{
    public const EMPLOYEE_MAX = 500;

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
        $isRegular = $this->input('type') === PayrollRun::TYPE_REGULAR;
        $isOffCycle = $this->input('type') === PayrollRun::TYPE_OFF_CYCLE;

        return [
            'type' => ['bail', 'required', 'string', Rule::in(PayrollRun::TYPES)],
            'pay_period_id' => $isRegular ? StoreSectionRequest::buildIdRules('required', PayPeriod::class) : ['prohibited'],
            'pay_date' => $isOffCycle ? ['bail', 'required', 'date_format:Y-m-d'] : ['prohibited'],
            'employee_ids' => $isOffCycle ? ['bail', 'required', 'array', 'min:1', 'max:'.self::EMPLOYEE_MAX] : ['prohibited'],
            'employee_ids.*' => ['bail', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, 'distinct', Rule::exists('employees', 'id')],
        ];
    }
}
