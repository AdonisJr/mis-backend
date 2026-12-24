<?php

namespace App\Http\Requests;

use App\Models\HrDocumentType;
use App\Models\OnboardingChecklistTemplate;
use App\Models\OnboardingChecklistTemplateItem;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveOnboardingTemplateRequest extends FormRequest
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
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.label' => ['required', 'string', 'max:150'],
            'items.*.kind' => ['required', 'string', Rule::in(OnboardingChecklistTemplateItem::KINDS)],
            'items.*.hr_document_type_id' => [
                'bail', 'nullable', 'prohibited_unless:items.*.kind,'.OnboardingChecklistTemplateItem::KIND_DOCUMENT,
                'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists(HrDocumentType::class, 'id')->where('is_active', true),
            ],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectDuplicateName($validator)];
    }

    /**
     * @return list<array{label: string, kind: string, hr_document_type_id: int|null, sort_order: int}> the items in submitted order
     */
    public function buildItemAttributes(): array
    {
        $itemAttributes = [];

        foreach (array_values($this->validated('items')) as $position => $submittedItem) {
            $itemAttributes[] = [
                'label' => $submittedItem['label'],
                'kind' => $submittedItem['kind'],
                'hr_document_type_id' => $submittedItem['hr_document_type_id'] ?? null,
                'sort_order' => $position + 1,
            ];
        }

        return $itemAttributes;
    }

    // resolved here, not in rules(), so an id that does not exist still validates first and answers 404 afterwards
    private function rejectDuplicateName(Validator $validator): void
    {
        if ($validator->errors()->has('name')) {
            return;
        }

        $isTaken = OnboardingChecklistTemplate::withSameName($this->input('name'))
            ->when($this->route('id') !== null, fn ($query) => $query->where('id', '!=', $this->route('id')))
            ->exists();

        if ($isTaken) {
            $validator->errors()->add('name', OnboardingChecklistTemplate::DUPLICATE_NAME_MESSAGE);
        }
    }
}
