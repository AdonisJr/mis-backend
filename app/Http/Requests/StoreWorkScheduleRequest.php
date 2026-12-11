<?php

namespace App\Http\Requests;

use App\Models\WorkSchedule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreWorkScheduleRequest extends FormRequest
{
    public const END_TIME_MESSAGE = 'The end time must be after the start time.';

    public const BREAK_MINUTES_MAX = 240;

    public const GRACE_MINUTES_MAX = 120;

    private const WEEKDAY_MAX = 7;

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
            'name' => ['required', 'string', 'max:100'],
            'break_minutes' => ['required', 'integer', 'between:0,'.self::BREAK_MINUTES_MAX],
            'grace_minutes' => ['required', 'integer', 'between:0,'.self::GRACE_MINUTES_MAX],
            'days' => ['required', 'array', 'min:1', 'max:'.self::WEEKDAY_MAX],
            'days.*.weekday' => ['required', 'integer', 'between:1,'.self::WEEKDAY_MAX, 'distinct'],
            'days.*.start_time' => ['required', 'date_format:H:i'],
            'days.*.end_time' => ['required', 'date_format:H:i'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectEndBeforeStart($validator),
            fn (Validator $validator) => $this->rejectTakenName($validator),
        ];
    }

    /** @return array<string, mixed> */
    public function buildScheduleAttributes(): array
    {
        $validatedFields = $this->validated();

        return [
            'name' => $validatedFields['name'],
            'break_minutes' => (int) $validatedFields['break_minutes'],
            'grace_minutes' => (int) $validatedFields['grace_minutes'],
        ];
    }

    /** @return list<array{weekday: int, start_time: string, end_time: string}> the day rows with the seconds the time columns store */
    public function buildDayRows(): array
    {
        return array_map(fn (array $day) => [
            'weekday' => (int) $day['weekday'],
            'start_time' => $day['start_time'].self::SECONDS_SUFFIX,
            'end_time' => $day['end_time'].self::SECONDS_SUFFIX,
        ], $this->validated('days'));
    }

    /** @return Builder<WorkSchedule> */
    protected function buildSameNameQuery(): Builder
    {
        return WorkSchedule::query()->withSameName($this->input('name'));
    }

    private function rejectEndBeforeStart(Validator $validator): void
    {
        foreach ($this->input('days', []) as $index => $day) {
            $this->rejectEndBeforeStartOnDay($validator, $index, $day);
        }
    }

    private function rejectEndBeforeStartOnDay(Validator $validator, int|string $index, mixed $day): void
    {
        if (! is_array($day) || $validator->errors()->has("days.$index.start_time") || $validator->errors()->has("days.$index.end_time")) {
            return;
        }

        if (isset($day['start_time'], $day['end_time']) && $day['end_time'] <= $day['start_time']) {
            $validator->errors()->add("days.$index.end_time", self::END_TIME_MESSAGE);
        }
    }

    private function rejectTakenName(Validator $validator): void
    {
        if ($validator->errors()->has('name') || ! $this->buildSameNameQuery()->exists()) {
            return;
        }

        $validator->errors()->add('name', StoreDepartmentRequest::NAME_TAKEN_MESSAGE);
    }
}
