<?php

namespace App\Http\Requests;

use App\Models\StatutoryTableVersion;
use App\Support\StatutoryPreviewBuilder;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class PreviewStatutoryContributionsRequest extends FormRequest
{
    public const NO_TABLE_MESSAGE = 'No active %s table is in force on the pay date.';

    private const PAY_DATE_FORMAT = 'Y-m-d';

    private const DEFAULT_FREQUENCY = 'monthly';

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
            'monthly_basic_salary' => ['bail', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.StoreJournalEntryRequest::AMOUNT_MAX],
            'pay_date' => ['nullable', 'date_format:'.self::PAY_DATE_FORMAT],
            'frequency' => ['nullable', 'string', Rule::in(StatutoryPreviewBuilder::FREQUENCIES)],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectMissingTables($validator),
        ];
    }

    public function resolvePayDate(): CarbonInterface
    {
        if (! $this->filled('pay_date')) {
            return Carbon::today();
        }

        return Carbon::createFromFormat('!'.self::PAY_DATE_FORMAT, (string) $this->input('pay_date'));
    }

    public function resolveFrequency(): string
    {
        return $this->filled('frequency') ? (string) $this->input('frequency') : self::DEFAULT_FREQUENCY;
    }

    private function rejectMissingTables(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $payDate = $this->resolvePayDate();

        foreach (StatutoryTableVersion::AGENCIES as $agency) {
            if (StatutoryTableVersion::findInForce($agency, $payDate) === null) {
                $validator->errors()->add('pay_date', sprintf(self::NO_TABLE_MESSAGE, $agency));
            }
        }
    }
}
