<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Support\LeaveDayCounter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class PreviewLeaveDayCountRequest extends FormRequest
{
    public const SPAN_MESSAGE = 'A leave request can cover at most 366 days.';

    public const HALF_DAY_RANGE_MESSAGE = 'A half day must start and end on the same date.';

    public const DATE_MIN = '2000-01-01';

    public const DATE_MAX = '2100-12-31';

    // the end date minus the start date, so 366 dates inclusive
    private const SPAN_MAX_DAYS = 365;

    /** @var list<string>|null */
    private ?array $workingDates = null;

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
            'start_date' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:'.self::DATE_MIN, 'before_or_equal:'.self::DATE_MAX],
            'end_date' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:start_date', 'before_or_equal:'.self::DATE_MAX],
            'half_day_portion' => ['nullable', 'string', Rule::in(LeaveRequest::PORTIONS)],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectLongSpan($validator),
            fn (Validator $validator) => $this->rejectHalfDayRange($validator),
        ];
    }

    /** @return list<string> the employee's working dates (Y-m-d) in the requested range */
    public function findWorkingDates(): array
    {
        return $this->workingDates ??= (new LeaveDayCounter($this->findEmployee()))->listWorkingDates($this->parseDate('start_date'), $this->parseDate('end_date'));
    }

    protected function findEmployee(): Employee
    {
        return Employee::findOrFail($this->input('employee_id'));
    }

    protected function parseDate(string $field): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $this->input($field));
    }

    private function rejectLongSpan(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['start_date', 'end_date'])) {
            return;
        }

        if ($this->parseDate('start_date')->diffInDays($this->parseDate('end_date')) > self::SPAN_MAX_DAYS) {
            $validator->errors()->add('end_date', self::SPAN_MESSAGE);
        }
    }

    private function rejectHalfDayRange(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['start_date', 'end_date', 'half_day_portion']) || $this->input('half_day_portion') === null) {
            return;
        }

        if ($this->input('start_date') !== $this->input('end_date')) {
            $validator->errors()->add('half_day_portion', self::HALF_DAY_RANGE_MESSAGE);
        }
    }
}
