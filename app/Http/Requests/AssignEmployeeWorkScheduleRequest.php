<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\WorkSchedule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AssignEmployeeWorkScheduleRequest extends FormRequest
{
    public const INACTIVE_SCHEDULE_MESSAGE = 'The work schedule is inactive.';

    public const EFFECTIVE_FROM_MESSAGE = AssignEmployeePayScheduleRequest::EFFECTIVE_FROM_MESSAGE;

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
            'work_schedule_id' => StoreSectionRequest::buildIdRules('required', WorkSchedule::class),
            'effective_from' => ['required', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectInactiveSchedule($validator),
            fn (Validator $validator) => $this->rejectStaleEffectiveFrom($validator),
        ];
    }

    private function rejectInactiveSchedule(Validator $validator): void
    {
        if ($validator->errors()->has('work_schedule_id')) {
            return;
        }

        if (! WorkSchedule::whereKey($this->input('work_schedule_id'))->where('is_active', true)->exists()) {
            $validator->errors()->add('work_schedule_id', self::INACTIVE_SCHEDULE_MESSAGE);
        }
    }

    // resolved here, not in rules(), so an id that does not exist still validates first and answers 404 afterwards
    private function rejectStaleEffectiveFrom(Validator $validator): void
    {
        $latestAssignment = Employee::find($this->route('id'))?->findLatestWorkScheduleAssignment();

        if ($validator->errors()->has('effective_from') || $latestAssignment === null) {
            return;
        }

        if ($this->input('effective_from') <= $latestAssignment->effective_from->toDateString()) {
            $validator->errors()->add('effective_from', self::EFFECTIVE_FROM_MESSAGE);
        }
    }
}
