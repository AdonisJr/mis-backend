<?php

namespace App\Http\Requests;

use App\Models\TaxExemptionCeiling;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreTaxExemptionCeilingRequest extends FormRequest
{
    public const NOT_LATER_MESSAGE = 'A new ceiling must start after %s.';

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
            'key' => ['bail', 'required', 'string', Rule::in(TaxExemptionCeiling::KEYS)],
            'amount' => StoreEmployeeLoanRequest::MONEY_RULES,
            'effective_from' => ['bail', 'required', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectDateNotLater($validator)];
    }

    // the controller checks again under the key lock
    private function rejectDateNotLater(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['key', 'effective_from'])) {
            return;
        }

        $latestDate = self::findLatestDate($this->input('key'));

        if ($latestDate !== null && $this->input('effective_from') <= $latestDate) {
            $validator->errors()->add('effective_from', sprintf(self::NOT_LATER_MESSAGE, $latestDate));
        }
    }

    public static function findLatestDate(string $key): ?string
    {
        $latestDate = TaxExemptionCeiling::where('key', $key)->max('effective_from');

        return $latestDate === null ? null : substr((string) $latestDate, 0, 10);
    }
}
