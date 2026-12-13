<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ShowLeaveCalendarRequest extends FormRequest
{
    public const SPAN_MESSAGE = 'The calendar range can cover at most 42 days.';

    // the end date minus the start date, so 42 dates inclusive
    private const SPAN_MAX_DAYS = 41;

    private const DATE_FORMAT = '!Y-m-d';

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
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'department_id' => ['nullable', 'integer'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectLongRange($validator),
        ];
    }

    public function findDateFrom(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat(self::DATE_FORMAT, $this->input('date_from'));
    }

    public function findDateTo(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat(self::DATE_FORMAT, $this->input('date_to'));
    }

    private function rejectLongRange(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['date_from', 'date_to'])) {
            return;
        }

        if ($this->findDateFrom()->diffInDays($this->findDateTo()) > self::SPAN_MAX_DAYS) {
            $validator->errors()->add('date_to', self::SPAN_MESSAGE);
        }
    }
}
