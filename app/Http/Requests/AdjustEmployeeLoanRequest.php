<?php

namespace App\Http\Requests;

use App\Models\EmployeeLoan;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AdjustEmployeeLoanRequest extends FormRequest
{
    public const EXCEEDS_BALANCE_MESSAGE = 'The amount cannot be greater than the loan balance.';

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
            'amount' => StoreEmployeeLoanRequest::MONEY_RULES,
            'reason' => ['required', 'string', 'max:500'],
            'paid_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectAmountAboveBalance($validator)];
    }

    public function resolvePaidOn(): string
    {
        return $this->filled('paid_on') ? (string) $this->validated('paid_on') : today()->toDateString();
    }

    // resolved here, not in rules(), so an id that does not exist still validates first and answers 404 afterwards
    private function rejectAmountAboveBalance(Validator $validator): void
    {
        $loan = EmployeeLoan::find($this->route('id'));

        if ($loan === null || ! $loan->isActive() || $validator->errors()->has('amount')) {
            return;
        }

        $amount = BigDecimal::of($this->input('amount'));

        if ($amount->isGreaterThan(BigDecimal::of($loan->balance))) {
            $validator->errors()->add('amount', self::EXCEEDS_BALANCE_MESSAGE);

            return;
        }

        if ($amount->isGreaterThan($loan->calculateAvailableBalance())) {
            $validator->errors()->add('amount', EmployeeLoan::EXCEEDS_AVAILABLE_MESSAGE);
        }
    }
}
