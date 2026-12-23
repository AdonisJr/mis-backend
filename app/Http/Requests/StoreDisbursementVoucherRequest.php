<?php

namespace App\Http\Requests;

use App\Models\Account;
use App\Models\DisbursementVoucher;
use App\Models\DisbursementVoucherLine;
use App\Models\Payee;
use App\Models\PostingMapping;
use App\Support\JournalPosting;
use App\Support\PaymentAllocation;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreDisbursementVoucherRequest extends FormRequest
{
    public const PAYEE_INACTIVE_MESSAGE = 'The payee is inactive.';

    public const LINE_ACCOUNT_MESSAGE = 'Choose an active, non-contra expense, asset or liability account.';

    public const WITHHOLDING_NOT_BELOW_GROSS_MESSAGE = 'The withholding tax must be less than the gross amount.';

    public const GROSS_OVER_LIMIT_MESSAGE = 'The lines total exceeds the journal line limit.';

    public const SOURCE_ACCOUNT_REQUIRED_MESSAGE = 'Choose a source account; no default account is mapped for this payment method.';

    public const SOURCE_ACCOUNT_TYPE_MESSAGE = 'The source account must be an asset account.';

    private const BLANK_WITHHOLDING = '0.00';

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->filled('withholding_tax_amount')) {
            $this->merge(['withholding_tax_amount' => self::BLANK_WITHHOLDING]);
        }

        $this->fillDefaultSourceAccount();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'payee_id' => StoreSectionRequest::buildIdRules('required', Payee::class),
            'voucher_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'particulars' => ['required', 'string', 'max:500'],
            'reference_no' => ['nullable', 'string', 'max:50'],
            'payment_method' => ['required', 'string', Rule::in(DisbursementVoucher::METHODS)],
            'source_account_id' => StoreSectionRequest::buildIdRules('required', Account::class),
            'withholding_tax_amount' => ['bail', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:'.StoreJournalEntryRequest::AMOUNT_MAX],
            'atc_code' => ['nullable', 'string', 'max:10'],
            'lines' => ['required', 'array', 'min:1', 'max:'.DisbursementVoucher::MAX_LINES],
            'lines.*.account_id' => StoreSectionRequest::buildIdRules('required', Account::class),
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.amount' => ['bail', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.StoreJournalEntryRequest::AMOUNT_MAX],
            'lines.*.remittance_agency' => ['nullable', 'string', Rule::in(DisbursementVoucherLine::REMITTANCE_AGENCIES), 'required_with:lines.*.remittance_month'],
            'lines.*.remittance_month' => ['nullable', 'date_format:Y-m', 'required_with:lines.*.remittance_agency'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['source_account_id.required' => self::SOURCE_ACCOUNT_REQUIRED_MESSAGE];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectInactivePayee($validator),
            fn (Validator $validator) => $this->rejectUnfitLineAccounts($validator),
            fn (Validator $validator) => $this->rejectUnfitSourceAccount($validator),
            fn (Validator $validator) => $this->rejectBadTotals($validator),
        ];
    }

    protected function canKeepPayee(int $payeeId): bool
    {
        return false;
    }

    private function fillDefaultSourceAccount(): void
    {
        $paymentMethod = $this->input('payment_method');

        if ($this->filled('source_account_id') || ! is_string($paymentMethod) || ! in_array($paymentMethod, DisbursementVoucher::METHODS, true)) {
            return;
        }

        $mappedAccountId = PostingMapping::where('purpose', DisbursementVoucher::SOURCE_PURPOSE_BY_METHOD[$paymentMethod])->value('account_id');

        if ($mappedAccountId !== null) {
            $this->merge(['source_account_id' => $mappedAccountId]);
        }
    }

    private function rejectInactivePayee(Validator $validator): void
    {
        if ($validator->errors()->has('payee_id')) {
            return;
        }

        $payee = Payee::find($this->integer('payee_id'));

        if ($payee->is_active || $this->canKeepPayee($payee->id)) {
            return;
        }

        $validator->errors()->add('payee_id', self::PAYEE_INACTIVE_MESSAGE);
    }

    private function rejectUnfitLineAccounts(Validator $validator): void
    {
        $submittedLines = $this->input('lines');

        if (! is_array($submittedLines)) {
            return;
        }

        $accountsById = Account::whereIn('id', $this->listValidLineAccountIds($validator, $submittedLines))->get()->keyBy('id');

        foreach (array_keys($submittedLines) as $lineIndex) {
            $account = $accountsById->get((int) $this->input("lines.$lineIndex.account_id"));

            if ($account === null || $validator->errors()->has("lines.$lineIndex.account_id")) {
                continue;
            }

            if (! $account->is_active || $account->is_contra || ! in_array($account->type, DisbursementVoucher::LINE_ACCOUNT_TYPES, true)) {
                $validator->errors()->add("lines.$lineIndex.account_id", self::LINE_ACCOUNT_MESSAGE);
            }
        }
    }

    /**
     * @param  array<int|string, mixed>  $submittedLines
     * @return list<int>
     */
    private function listValidLineAccountIds(Validator $validator, array $submittedLines): array
    {
        $accountIds = [];

        foreach (array_keys($submittedLines) as $lineIndex) {
            if (! $validator->errors()->has("lines.$lineIndex.account_id")) {
                $accountIds[] = (int) $this->input("lines.$lineIndex.account_id");
            }
        }

        return $accountIds;
    }

    private function rejectUnfitSourceAccount(Validator $validator): void
    {
        if ($validator->errors()->has('source_account_id')) {
            return;
        }

        $sourceAccount = Account::find($this->integer('source_account_id'));

        if (! $sourceAccount->is_active) {
            $validator->errors()->add('source_account_id', JournalPosting::ACCOUNT_INACTIVE_MESSAGE);
        }

        if ($sourceAccount->type !== Account::TYPE_ASSET) {
            $validator->errors()->add('source_account_id', self::SOURCE_ACCOUNT_TYPE_MESSAGE);
        }
    }

    private function rejectBadTotals(Validator $validator): void
    {
        $hasBadAmounts = collect($validator->errors()->keys())->contains(fn (string $key) => str_starts_with($key, 'lines') || $key === 'withholding_tax_amount');

        if ($hasBadAmounts) {
            return;
        }

        $grossAmount = PaymentAllocation::sumAmounts(collect($this->input('lines'))->pluck('amount')->map(fn ($amount) => (string) $amount));

        if ($grossAmount->isGreaterThan(StoreJournalEntryRequest::AMOUNT_MAX)) {
            $validator->errors()->add('lines', self::GROSS_OVER_LIMIT_MESSAGE);

            return;
        }

        if (BigDecimal::of((string) $this->input('withholding_tax_amount'))->isGreaterThanOrEqualTo($grossAmount)) {
            $validator->errors()->add('withholding_tax_amount', self::WITHHOLDING_NOT_BELOW_GROSS_MESSAGE);
        }
    }
}
