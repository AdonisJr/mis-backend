<?php

namespace App\Http\Requests;

use App\Models\Account;
use App\Models\Payee;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StorePayeeRequest extends FormRequest
{
    public const NAME_TAKEN_MESSAGE = 'The name has already been taken.';

    public const DEFAULT_ACCOUNT_MESSAGE = 'The default account must be an active expense account.';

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
            'name' => ['required', 'string', 'max:150'],
            'tin' => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string', 'max:255'],
            'contact_no' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'default_expense_account_id' => StoreSectionRequest::buildIdRules('nullable', Account::class),
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectTakenName($validator),
            fn (Validator $validator) => $this->rejectUnfitDefaultAccount($validator),
        ];
    }

    /** @return Builder<Payee> */
    protected function buildSameNameQuery(): Builder
    {
        return Payee::query()->withSameName($this->input('name'));
    }

    private function rejectTakenName(Validator $validator): void
    {
        if ($validator->errors()->has('name')) {
            return;
        }

        if (! $this->buildSameNameQuery()->exists()) {
            return;
        }

        $validator->errors()->add('name', self::NAME_TAKEN_MESSAGE);
    }

    private function rejectUnfitDefaultAccount(Validator $validator): void
    {
        if ($validator->errors()->has('default_expense_account_id') || ! $this->filled('default_expense_account_id')) {
            return;
        }

        $defaultAccount = Account::find($this->integer('default_expense_account_id'));

        if ($defaultAccount->is_active && $defaultAccount->type === Account::TYPE_EXPENSE) {
            return;
        }

        $validator->errors()->add('default_expense_account_id', self::DEFAULT_ACCOUNT_MESSAGE);
    }
}
