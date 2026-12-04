<?php

namespace App\Http\Requests;

use App\Models\Account;
use App\Models\BankDeposit;
use App\Models\CashierCloseout;
use App\Models\PostingMapping;
use App\Support\JournalPosting;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreBankDepositRequest extends FormRequest
{
    public const BANK_ACCOUNT_REQUIRED_MESSAGE = 'Choose a bank account: none is mapped to Cash in bank.';

    public const BANK_ACCOUNT_TYPE_MESSAGE = 'The bank account must be an asset account.';

    public const LINE_EMPTY_MESSAGE = 'Enter a cash or check amount above zero.';

    public const CLOSEOUT_NOT_VERIFIED_MESSAGE = 'Only verified closeouts can be deposited.';

    public const DATE_BEFORE_CLOSEOUT_MESSAGE = "The deposit date cannot be before a linked closeout's business date.";

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('bank_account_id')) {
            return;
        }

        $mappedAccountId = PostingMapping::where('purpose', PostingMapping::PURPOSE_CASH_IN_BANK)->value('account_id');

        if ($mappedAccountId !== null) {
            $this->merge(['bank_account_id' => $mappedAccountId]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $amountRules = ['bail', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:'.StorePaymentRequest::AMOUNT_MAX];

        return [
            'deposit_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'bank_account_id' => StoreSectionRequest::buildIdRules('required', Account::class),
            'slip_reference' => ['required', 'string', 'max:50'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'closeouts' => ['required', 'array', 'min:1', 'max:'.BankDeposit::MAX_CLOSEOUTS],
            'closeouts.*.cashier_closeout_id' => [...StoreSectionRequest::buildIdRules('required', CashierCloseout::class), 'distinct'],
            'closeouts.*.cash_amount' => $amountRules,
            'closeouts.*.check_amount' => $amountRules,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['bank_account_id.required' => self::BANK_ACCOUNT_REQUIRED_MESSAGE];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectEmptyLines($validator),
            fn (Validator $validator) => $this->rejectUnfitBankAccount($validator),
            fn (Validator $validator) => $this->rejectUnfitCloseouts($validator),
        ];
    }

    private function rejectEmptyLines(Validator $validator): void
    {
        if ($validator->errors()->has('closeouts')) {
            return;
        }

        foreach (array_keys($this->input('closeouts')) as $lineIndex) {
            $this->rejectEmptyLine($validator, $lineIndex);
        }
    }

    private function rejectEmptyLine(Validator $validator, int $lineIndex): void
    {
        $linePrefix = 'closeouts.'.$lineIndex.'.';
        $hasAmountError = $validator->errors()->has($linePrefix.'cash_amount') || $validator->errors()->has($linePrefix.'check_amount');

        if ($hasAmountError) {
            return;
        }

        $lineTotal = BigDecimal::of((string) $this->input($linePrefix.'cash_amount'))->plus((string) $this->input($linePrefix.'check_amount'));

        if ($lineTotal->isZero()) {
            $validator->errors()->add($linePrefix.'amount', self::LINE_EMPTY_MESSAGE);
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
            $validator->errors()->add('bank_account_id', self::BANK_ACCOUNT_TYPE_MESSAGE);
        }
    }

    private function rejectUnfitCloseouts(Validator $validator): void
    {
        if ($validator->errors()->has('closeouts')) {
            return;
        }

        $closeoutsById = CashierCloseout::whereIn('id', array_column($this->input('closeouts'), 'cashier_closeout_id'))->get()->keyBy('id');

        foreach ($this->input('closeouts') as $lineIndex => $submittedLine) {
            $this->rejectUnfitCloseout($validator, $lineIndex, $closeoutsById->get((int) ($submittedLine['cashier_closeout_id'] ?? 0)));
        }
    }

    private function rejectUnfitCloseout(Validator $validator, int $lineIndex, ?CashierCloseout $closeout): void
    {
        $idKey = 'closeouts.'.$lineIndex.'.cashier_closeout_id';

        if ($validator->errors()->has($idKey) || $closeout === null) {
            return;
        }

        if ($closeout->status !== CashierCloseout::STATUS_VERIFIED) {
            $validator->errors()->add($idKey, self::CLOSEOUT_NOT_VERIFIED_MESSAGE);

            return;
        }

        $isBeforeBusinessDate = ! $validator->errors()->has('deposit_date') && $this->input('deposit_date') < $closeout->business_date->toDateString();

        if ($isBeforeBusinessDate) {
            $validator->errors()->add('deposit_date', self::DATE_BEFORE_CLOSEOUT_MESSAGE);
        }
    }
}
