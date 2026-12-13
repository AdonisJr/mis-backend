<?php

namespace App\Http\Requests;

use App\Models\PayPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ListDailyRecordsRequest extends FormRequest
{
    public const RANGE_DAYS_MAX = 31;

    public const RANGE_TOO_LONG_MESSAGE = 'The date range cannot be longer than 31 days.';

    private ?PayPeriod $payPeriod = null;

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
            'pay_period_id' => ['bail', 'nullable', 'required_without:date_from', 'integer', Rule::exists(PayPeriod::class, 'id')],
            'date_from' => ['nullable', 'required_without:pay_period_id', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'required_with:date_from', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'department_id' => ['nullable', 'integer'],
            'employee_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectLongRange($validator)];
    }

    public function isPeriodMode(): bool
    {
        return $this->filled('pay_period_id');
    }

    public function findPayPeriod(): ?PayPeriod
    {
        if ($this->isPeriodMode() && $this->payPeriod === null) {
            $this->payPeriod = PayPeriod::find($this->validated('pay_period_id'));
        }

        return $this->payPeriod;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the first and last date to show */
    public function resolveDateRange(): array
    {
        $payPeriod = $this->findPayPeriod();

        if ($payPeriod !== null) {
            return [$payPeriod->start_date->toImmutable(), $payPeriod->end_date->toImmutable()];
        }

        return [CarbonImmutable::parse($this->validated('date_from'))->startOfDay(), CarbonImmutable::parse($this->validated('date_to'))->startOfDay()];
    }

    private function rejectLongRange(Validator $validator): void
    {
        if ($this->isPeriodMode() || $validator->errors()->has('date_from') || $validator->errors()->has('date_to')) {
            return;
        }

        $dayCount = CarbonImmutable::parse($this->input('date_from'))->diffInDays(CarbonImmutable::parse($this->input('date_to'))) + 1;

        if ($dayCount > self::RANGE_DAYS_MAX) {
            $validator->errors()->add('date_to', self::RANGE_TOO_LONG_MESSAGE);
        }
    }
}
