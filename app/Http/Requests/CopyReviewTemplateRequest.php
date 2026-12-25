<?php

namespace App\Http\Requests;

use App\Models\ReviewTemplate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CopyReviewTemplateRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:100'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectDuplicateName($validator)];
    }

    private function rejectDuplicateName(Validator $validator): void
    {
        if ($validator->errors()->has('name')) {
            return;
        }

        if (ReviewTemplate::withSameName($this->input('name'))->exists()) {
            $validator->errors()->add('name', ReviewTemplate::DUPLICATE_NAME_MESSAGE);
        }
    }
}
