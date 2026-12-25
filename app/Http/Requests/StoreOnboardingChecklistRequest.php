<?php

namespace App\Http\Requests;

use App\Models\OnboardingChecklistTemplate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOnboardingChecklistRequest extends FormRequest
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
            'onboarding_template_id' => ['bail', 'required', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists(OnboardingChecklistTemplate::class, 'id')],
        ];
    }
}
