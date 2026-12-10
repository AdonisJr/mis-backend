<?php

namespace App\Http\Requests;

use App\Models\Account;
use App\Models\DisbursementVoucher;
use Illuminate\Validation\Rule;

class ShowCheckRegisterRequest extends ShowIncomeStatementRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'source_account_id' => StoreSectionRequest::buildIdRules('nullable', Account::class),
            'payment_method' => ['nullable', 'string', Rule::in(DisbursementVoucher::METHODS)],
        ];
    }
}
