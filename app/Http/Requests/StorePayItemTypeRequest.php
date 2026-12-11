<?php

namespace App\Http\Requests;

use App\Models\Account;
use App\Models\PayItemType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StorePayItemTypeRequest extends FormRequest
{
    public const ACCOUNT_TYPE_MESSAGE = 'An earning needs an expense account and a deduction needs a liability or asset account.';

    public const ACCOUNT_INACTIVE_MESSAGE = 'The account is inactive.';

    public const SYSTEM_FIXED_MESSAGE = 'The code and kind of a system pay item type cannot change.';

    public const KIND_USED_MESSAGE = 'The kind of a used pay item type cannot change.';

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
            'kind' => ['required', 'string', Rule::in(PayItemType::KINDS)],
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9_]+$/'],
            'name' => ['required', 'string', 'max:100'],
            'taxable' => ['required', 'string', Rule::in(PayItemType::TAXABLE_OPTIONS)],
            'is_thirteenth_month_basic' => ['required', 'boolean'],
            'is_sss_base' => ['required', 'boolean'],
            'is_philhealth_base' => ['required', 'boolean'],
            'is_pagibig_base' => ['required', 'boolean'],
            'account_id' => StoreSectionRequest::buildIdRules('required', Account::class),
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectTakenCode($validator),
            fn (Validator $validator) => $this->rejectTakenName($validator),
            fn (Validator $validator) => $this->rejectUnusableAccount($validator),
        ];
    }

    /**
     * @return array<string, mixed> the pay item type columns
     */
    public function buildTypeAttributes(): array
    {
        $validatedFields = $this->validated();

        return [
            'kind' => $validatedFields['kind'],
            'code' => $validatedFields['code'],
            'name' => $validatedFields['name'],
            'taxable' => $validatedFields['taxable'],
            'is_thirteenth_month_basic' => $this->boolean('is_thirteenth_month_basic'),
            'is_sss_base' => $this->boolean('is_sss_base'),
            'is_philhealth_base' => $this->boolean('is_philhealth_base'),
            'is_pagibig_base' => $this->boolean('is_pagibig_base'),
            'account_id' => (int) $validatedFields['account_id'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $typeCode = $this->input('code');

        if (! is_string($typeCode)) {
            return;
        }

        // stored upper-case, so a case-insensitive uniqueness check needs no special index
        $this->merge(['code' => mb_strtoupper(trim($typeCode))]);
    }

    /** @return Builder<PayItemType> */
    protected function buildSameNameQuery(): Builder
    {
        return PayItemType::query()->withSameName($this->input('name'));
    }

    /** @return Builder<PayItemType> */
    protected function buildSameCodeQuery(): Builder
    {
        return PayItemType::query()->withSameCode($this->input('code'));
    }

    protected function isCurrentAccount(): bool
    {
        return false;
    }

    private function rejectTakenCode(Validator $validator): void
    {
        if ($validator->errors()->has('code') || ! $this->buildSameCodeQuery()->exists()) {
            return;
        }

        $validator->errors()->add('code', StoreDepartmentRequest::CODE_TAKEN_MESSAGE);
    }

    private function rejectTakenName(Validator $validator): void
    {
        if ($validator->errors()->has('name') || ! $this->buildSameNameQuery()->exists()) {
            return;
        }

        $validator->errors()->add('name', StoreDepartmentRequest::NAME_TAKEN_MESSAGE);
    }

    private function rejectUnusableAccount(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['account_id', 'kind']) || $this->isCurrentAccount()) {
            return;
        }

        $account = Account::find($this->input('account_id'));

        if (! $account->is_active) {
            $validator->errors()->add('account_id', self::ACCOUNT_INACTIVE_MESSAGE);

            return;
        }

        if (! in_array($account->type, PayItemType::ACCOUNT_TYPES_BY_KIND[$this->input('kind')], true)) {
            $validator->errors()->add('account_id', self::ACCOUNT_TYPE_MESSAGE);
        }
    }
}
