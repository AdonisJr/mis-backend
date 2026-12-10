<?php

namespace App\Http\Requests;

use App\Models\DisbursementVoucher;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReleaseDisbursementVoucherRequest extends FormRequest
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
        $storedMethod = $this->findStoredMethod();
        $isCheck = $storedMethod === DisbursementVoucher::METHOD_CHECK;
        $isBankTransfer = $storedMethod === DisbursementVoucher::METHOD_BANK_TRANSFER;

        return [
            'release_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'check_number' => ['nullable', Rule::requiredIf($isCheck), 'string', 'max:30'],
            'check_date' => ['nullable', Rule::requiredIf($isCheck), 'date_format:Y-m-d'],
            'bank_reference' => ['nullable', Rule::requiredIf($isBankTransfer), 'string', 'max:50'],
        ];
    }

    private function findStoredMethod(): ?string
    {
        return DisbursementVoucher::whereKey($this->route('id'))->value('payment_method');
    }
}
