<?php

namespace App\Http\Requests;

use App\Models\PayItemType;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreEmployeeLoanRequest extends FormRequest
{
    public const MONEY_RULES = ['bail', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.StoreJournalEntryRequest::AMOUNT_MAX];

    public const LOAN_TYPE_MESSAGE = 'A loan needs a loan or advance deduction type that does not reduce pay bases.';

    public const AMORTIZATION_MESSAGE = 'The amortization cannot be greater than the principal.';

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
            'pay_item_type_id' => StoreSectionRequest::buildIdRules('required', PayItemType::class),
            'principal' => self::MONEY_RULES,
            'amortization' => self::MONEY_RULES,
            'start_date' => ['required', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectIneligibleType($validator),
            fn (Validator $validator) => $this->rejectAmortizationAbovePrincipal($validator),
        ];
    }

    private function rejectIneligibleType(Validator $validator): void
    {
        if ($validator->errors()->has('pay_item_type_id')) {
            return;
        }

        if (! PayItemType::find($this->input('pay_item_type_id'))->isLoanEligible()) {
            $validator->errors()->add('pay_item_type_id', self::LOAN_TYPE_MESSAGE);
        }
    }

    private function rejectAmortizationAbovePrincipal(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['principal', 'amortization'])) {
            return;
        }

        if (BigDecimal::of($this->input('amortization'))->isGreaterThan(BigDecimal::of($this->input('principal')))) {
            $validator->errors()->add('amortization', self::AMORTIZATION_MESSAGE);
        }
    }
}
