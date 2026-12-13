<?php

namespace App\Http\Requests;

use App\Models\Holiday;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreHolidayRequest extends FormRequest
{
    public const DATE_TAKEN_MESSAGE = 'A holiday already exists on this date.';

    private const DATE_MIN = GeneratePayPeriodsRequest::YEAR_MIN.'-01-01';

    private const DATE_MAX = GeneratePayPeriodsRequest::YEAR_MAX.'-12-31';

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
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.self::DATE_MIN, 'before_or_equal:'.self::DATE_MAX],
            'name' => ['required', 'string', 'max:100'],
            'type' => ['required', 'string', Rule::in(Holiday::TYPES)],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectTakenDate($validator)];
    }

    /** @return Builder<Holiday> */
    protected function buildSameDateQuery(): Builder
    {
        return Holiday::query()->whereDate('date', $this->input('date'));
    }

    private function rejectTakenDate(Validator $validator): void
    {
        if ($validator->errors()->has('date') || ! $this->buildSameDateQuery()->exists()) {
            return;
        }

        $validator->errors()->add('date', self::DATE_TAKEN_MESSAGE);
    }
}
