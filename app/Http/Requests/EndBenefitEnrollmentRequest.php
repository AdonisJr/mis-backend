<?php

namespace App\Http\Requests;

use App\Models\BenefitEnrollment;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class EndBenefitEnrollmentRequest extends FormRequest
{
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
            'end_date' => ['required', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectEndBeforeStart($validator)];
    }

    private function rejectEndBeforeStart(Validator $validator): void
    {
        $enrollment = BenefitEnrollment::find($this->route('id'));

        if ($enrollment === null || $validator->errors()->has('end_date')) {
            return;
        }

        if ($this->input('end_date') < $enrollment->effective_date->toDateString()) {
            $validator->errors()->add('end_date', BenefitEnrollment::END_BEFORE_START_MESSAGE);
        }
    }
}
