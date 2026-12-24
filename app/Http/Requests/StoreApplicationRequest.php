<?php

namespace App\Http\Requests;

use App\Models\Application;
use App\Models\JobOpening;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreApplicationRequest extends FormRequest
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
            'job_opening_id' => ['bail', 'required', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists(JobOpening::class, 'id')],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectUnusableOpening($validator)];
    }

    // resolved here, not in rules(), so an applicant id that does not exist still validates first and answers 404 afterwards
    private function rejectUnusableOpening(Validator $validator): void
    {
        if ($validator->errors()->has('job_opening_id')) {
            return;
        }

        $jobOpeningId = (int) $this->input('job_opening_id');

        if (! JobOpening::findOrFail($jobOpeningId)->isOpen()) {
            $validator->errors()->add('job_opening_id', Application::OPENING_NOT_OPEN_MESSAGE);

            return;
        }

        if (Application::where('applicant_id', $this->route('id'))->where('job_opening_id', $jobOpeningId)->exists()) {
            $validator->errors()->add('job_opening_id', Application::DUPLICATE_MESSAGE);
        }
    }
}
