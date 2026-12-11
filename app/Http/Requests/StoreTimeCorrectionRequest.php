<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\TimeCorrection;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreTimeCorrectionRequest extends FormRequest
{
    public const TIME_OUT_MESSAGE = 'The time out must be after the time in.';

    public const PENDING_EXISTS_MESSAGE = 'A pending correction already exists for this employee and date.';

    private const SECONDS_SUFFIX = ':00';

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
            'employee_id' => StoreSectionRequest::buildIdRules('required', Employee::class),
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'time_in' => ['nullable', 'required_without:time_out', 'date_format:H:i'],
            'time_out' => ['nullable', 'required_without:time_in', 'date_format:H:i'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectTimeOutBeforeTimeIn($validator),
            fn (Validator $validator) => $this->rejectPendingDuplicate($validator),
        ];
    }

    /** @return array<string, mixed> the correction columns; a time is stored with seconds, an absent one as null */
    public function buildCorrectionAttributes(): array
    {
        return [
            'date' => $this->validated('date'),
            'time_in' => $this->buildStoredTime($this->validated('time_in')),
            'time_out' => $this->buildStoredTime($this->validated('time_out')),
            'reason' => $this->validated('reason'),
        ];
    }

    private function buildStoredTime(?string $time): ?string
    {
        return $time === null ? null : $time.self::SECONDS_SUFFIX;
    }

    private function rejectTimeOutBeforeTimeIn(Validator $validator): void
    {
        if ($validator->errors()->has('time_in') || $validator->errors()->has('time_out')) {
            return;
        }

        if ($this->filled('time_in') && $this->filled('time_out') && $this->input('time_out') <= $this->input('time_in')) {
            $validator->errors()->add('time_out', self::TIME_OUT_MESSAGE);
        }
    }

    private function rejectPendingDuplicate(Validator $validator): void
    {
        if ($validator->errors()->has('employee_id') || $validator->errors()->has('date')) {
            return;
        }

        if (TimeCorrection::where('employee_id', $this->input('employee_id'))->whereDate('date', $this->input('date'))->where('status', TimeCorrection::STATUS_PENDING)->exists()) {
            $validator->errors()->add('date', self::PENDING_EXISTS_MESSAGE);
        }
    }
}
