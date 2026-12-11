<?php

namespace App\Http\Requests;

use App\Models\PaySchedule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StorePayScheduleRequest extends FormRequest
{
    public const FIRST_CUTOFF_END_DAY_MAX = 27;

    public const WEEKDAY_MAX = 7;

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
            'frequency' => ['required', 'string', Rule::in(PaySchedule::FREQUENCIES)],
            'first_cutoff_end_day' => ['exclude_unless:frequency,'.PaySchedule::FREQUENCY_SEMI_MONTHLY, 'required', 'integer', 'between:1,'.self::FIRST_CUTOFF_END_DAY_MAX],
            'pay_weekday' => ['exclude_unless:frequency,'.PaySchedule::FREQUENCY_WEEKLY, 'required', 'integer', 'between:1,'.self::WEEKDAY_MAX],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectTakenName($validator)];
    }

    /**
     * @return array<string, mixed> the schedule columns; the rule column that does not belong to the frequency is null
     */
    public function buildScheduleAttributes(): array
    {
        $validatedFields = $this->validated();

        return [
            'name' => $validatedFields['name'],
            'frequency' => $validatedFields['frequency'],
            'first_cutoff_end_day' => isset($validatedFields['first_cutoff_end_day']) ? (int) $validatedFields['first_cutoff_end_day'] : null,
            'pay_weekday' => isset($validatedFields['pay_weekday']) ? (int) $validatedFields['pay_weekday'] : null,
        ];
    }

    /** @return Builder<PaySchedule> */
    protected function buildSameNameQuery(): Builder
    {
        return PaySchedule::query()->withSameName($this->input('name'));
    }

    private function rejectTakenName(Validator $validator): void
    {
        if ($validator->errors()->has('name') || ! $this->buildSameNameQuery()->exists()) {
            return;
        }

        $validator->errors()->add('name', StoreDepartmentRequest::NAME_TAKEN_MESSAGE);
    }
}
