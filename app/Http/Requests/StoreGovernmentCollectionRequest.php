<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesBankAccount;
use App\Models\Account;
use App\Models\GovernmentClaim;
use App\Models\GovernmentClaimLine;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreGovernmentCollectionRequest extends FormRequest
{
    use ValidatesBankAccount;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->fillDefaultBankAccount();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'collection_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['bail', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.StorePaymentRequest::AMOUNT_MAX],
            'reference_no' => ['required', 'string', 'max:50'],
            'bank_account_id' => StoreSectionRequest::buildIdRules('required', Account::class),
            'remarks' => ['nullable', 'string', 'max:500'],
            'line_ids' => ['required', 'array', 'min:1', 'max:'.GovernmentClaim::MAX_LINES],
            'line_ids.*' => [...StoreSectionRequest::buildIdRules('required', GovernmentClaimLine::class), 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['bank_account_id.required' => StoreBankDepositRequest::BANK_ACCOUNT_REQUIRED_MESSAGE];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectUnfitBankAccount($validator)];
    }
}
