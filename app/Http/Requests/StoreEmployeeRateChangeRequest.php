<?php

namespace App\Http\Requests;

use App\Models\Employee;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreEmployeeRateChangeRequest extends FormRequest
{
    public const EFFECTIVE_DATE_MESSAGE = 'The effective date must be after the latest rate change.';

    public const NO_PAY_BASIS_MESSAGE = 'Set the employee pay basis before adding a rate.';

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
            'rate' => ['bail', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.StoreJournalEntryRequest::AMOUNT_MAX],
            'effective_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:500'],
            'approved_by' => ['nullable', 'string', 'max:150'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectUnusableEmployee($validator)];
    }

    // resolved here, not in rules(), so an id that does not exist still validates first and answers 404 afterwards
    private function rejectUnusableEmployee(Validator $validator): void
    {
        $employee = Employee::find($this->route('id'));

        if ($employee === null) {
            return;
        }

        if ($employee->pay_basis === null) {
            $validator->errors()->add('pay_basis', self::NO_PAY_BASIS_MESSAGE);
        }

        $latestRateChange = $employee->findLatestRateChange();

        if ($validator->errors()->has('effective_date') || $latestRateChange === null) {
            return;
        }

        if ($this->input('effective_date') <= $latestRateChange->effective_date->toDateString()) {
            $validator->errors()->add('effective_date', self::EFFECTIVE_DATE_MESSAGE);
        }
    }
}
