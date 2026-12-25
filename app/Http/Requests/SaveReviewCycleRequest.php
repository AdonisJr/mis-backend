<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\ReviewCycle;
use App\Models\ReviewCycleTemplate;
use App\Models\ReviewTemplate;
use App\Models\SchoolYear;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveReviewCycleRequest extends FormRequest
{
    public const INACTIVE_TEMPLATE_MESSAGE = 'The template is inactive.';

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
            'name' => ['required', 'string', 'max:150'],
            'school_year_id' => ['bail', 'required', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists(SchoolYear::class, 'id')],
            'period' => ['required', 'string', 'max:50'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'assignments' => ['required', 'array', 'min:1', 'max:200'],
            'assignments.*.review_template_id' => ['bail', 'required', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists(ReviewTemplate::class, 'id')],
            'assignments.*.position_id' => ['bail', 'required', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists('positions', 'id')],
            'assignments.*.employment_type' => ['nullable', 'string', Rule::in(Employee::EMPLOYMENT_TYPES)],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectDuplicatePairs($validator),
            fn (Validator $validator) => $this->rejectInactiveTemplates($validator),
        ];
    }

    // only when every assignment is well formed, so the pair keys are clean
    private function rejectDuplicatePairs(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['assignments', 'assignments.*'])) {
            return;
        }

        $pairKeys = collect($this->input('assignments'))
            ->map(fn (array $assignment) => $assignment['position_id'].'|'.($assignment['employment_type'] ?? ''));

        if ($pairKeys->unique()->count() !== $pairKeys->count()) {
            $validator->errors()->add('assignments', ReviewCycle::DUPLICATE_ASSIGNMENT_MESSAGE);
        }
    }

    // a template already mapped on this cycle stays valid, so an unchanged draft still saves after the template is deactivated
    private function rejectInactiveTemplates(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['assignments', 'assignments.*'])) {
            return;
        }

        $inactiveIds = ReviewTemplate::whereIn('id', collect($this->input('assignments'))->pluck('review_template_id'))
            ->where('is_active', false)
            ->whereNotIn('id', $this->listMappedTemplateIds())
            ->pluck('id')
            ->all();

        foreach ($this->input('assignments') as $index => $assignment) {
            if (in_array((int) $assignment['review_template_id'], $inactiveIds, true)) {
                $validator->errors()->add('assignments.'.$index.'.review_template_id', self::INACTIVE_TEMPLATE_MESSAGE);
            }
        }
    }

    /** @return list<int> */
    private function listMappedTemplateIds(): array
    {
        if ($this->route('id') === null) {
            return [];
        }

        return ReviewCycleTemplate::where('review_cycle_id', $this->route('id'))->pluck('review_template_id')->all();
    }
}
