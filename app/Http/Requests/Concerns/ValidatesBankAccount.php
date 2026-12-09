<?php

namespace App\Http\Requests\Concerns;

use App\Http\Requests\StoreBankDepositRequest;
use App\Models\Account;
use App\Models\PostingMapping;
use App\Support\JournalPosting;
use Illuminate\Validation\Validator;

/** Bank account fallback and fitness checks shared by the requests that book money into a bank account. */
trait ValidatesBankAccount
{
    protected function fillDefaultBankAccount(): void
    {
        if ($this->filled('bank_account_id')) {
            return;
        }

        $mappedAccountId = PostingMapping::where('purpose', PostingMapping::PURPOSE_CASH_IN_BANK)->value('account_id');

        if ($mappedAccountId !== null) {
            $this->merge(['bank_account_id' => $mappedAccountId]);
        }
    }

    private function rejectUnfitBankAccount(Validator $validator): void
    {
        if ($validator->errors()->has('bank_account_id')) {
            return;
        }

        $bankAccount = Account::find($this->integer('bank_account_id'));

        if (! $bankAccount->is_active) {
            $validator->errors()->add('bank_account_id', JournalPosting::ACCOUNT_INACTIVE_MESSAGE);
        }

        if ($bankAccount->type !== Account::TYPE_ASSET) {
            $validator->errors()->add('bank_account_id', StoreBankDepositRequest::BANK_ACCOUNT_TYPE_MESSAGE);
        }
    }
}
