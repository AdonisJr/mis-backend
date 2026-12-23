<?php

namespace App\Http\Requests;

use App\Models\Employee;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreFinalPayRunRequest extends FormRequest
{
    public const BEFORE_SEPARATION_MESSAGE = 'The pay date cannot be before the separation date.';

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
            'pay_date' => ['bail', 'required', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectDateBeforeSeparation($validator)];
    }

    // an unknown or active employee is the controller's 404 and refusal
    private function rejectDateBeforeSeparation(Validator $validator): void
    {
        if ($validator->errors()->has('pay_date')) {
            return;
        }

        $separationDate = Employee::find($this->route('id'))?->separation_date;

        if ($separationDate !== null && $this->input('pay_date') < $separationDate->toDateString()) {
            $validator->errors()->add('pay_date', self::BEFORE_SEPARATION_MESSAGE);
        }
    }
}
