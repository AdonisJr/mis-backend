<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\PayItemType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StorePayrollAdjustmentRequest extends FormRequest
{
    public const SYSTEM_TYPE_MESSAGE = 'A system pay item type cannot be an adjustment.';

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
            'employee_id' => StoreSectionRequest::buildIdRules('required', Employee::class),
            ...$this->buildAdjustmentRules(),
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectSystemType($validator)];
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    protected function buildAdjustmentRules(): array
    {
        return [
            'pay_item_type_id' => StoreSectionRequest::buildIdRules('required', PayItemType::class),
            'amount' => StoreEmployeeLoanRequest::MONEY_RULES,
            'reason' => ['required', 'string', 'max:'.CancelPayrollRunRequest::REASON_MAX],
        ];
    }

    private function rejectSystemType(Validator $validator): void
    {
        if ($validator->errors()->has('pay_item_type_id')) {
            return;
        }

        if (PayItemType::find($this->input('pay_item_type_id'))->is_system) {
            $validator->errors()->add('pay_item_type_id', self::SYSTEM_TYPE_MESSAGE);
        }
    }
}
