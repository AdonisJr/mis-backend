<?php

namespace App\Http\Requests;

use App\Models\PreviousEmployerIncome;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StorePreviousEmployerIncomeRequest extends FormRequest
{
    public const AMOUNT_RULES = ['bail', 'required', 'numeric', 'decimal:0,2', 'gte:0', 'max:'.StoreJournalEntryRequest::AMOUNT_MAX];

    public const DUPLICATE_YEAR_MESSAGE = 'The employee already has previous-employer income for this year.';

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
            'year' => ['bail', 'required', 'integer', 'between:2000,2100'],
            'employer_name' => ['required', 'string', 'max:150'],
            'employer_tin' => ['nullable', 'string', 'max:20'],
            'taxable_compensation' => self::AMOUNT_RULES,
            'non_taxable_compensation' => self::AMOUNT_RULES,
            'tax_withheld' => self::AMOUNT_RULES,
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectDuplicateYear($validator)];
    }

    // the employee id of the route, or of the income being updated
    protected function findEmployeeId(): int
    {
        return (int) $this->route('id');
    }

    protected function findOwnId(): ?int
    {
        return null;
    }

    private function rejectDuplicateYear(Validator $validator): void
    {
        if ($validator->errors()->has('year')) {
            return;
        }

        $ownId = $this->findOwnId();
        $isDuplicate = PreviousEmployerIncome::where('employee_id', $this->findEmployeeId())
            ->where('year', $this->input('year'))
            ->when($ownId !== null, fn ($query) => $query->whereKeyNot($ownId))
            ->exists();

        if ($isDuplicate) {
            $validator->errors()->add('year', self::DUPLICATE_YEAR_MESSAGE);
        }
    }
}
