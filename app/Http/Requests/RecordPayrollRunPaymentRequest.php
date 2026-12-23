<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesBankAccount;
use App\Models\Account;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class RecordPayrollRunPaymentRequest extends FormRequest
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
            'payment_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'bank_account_id' => StoreSectionRequest::buildIdRules('required', Account::class),
            'bank_reference' => ['nullable', 'string', 'max:50'],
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
