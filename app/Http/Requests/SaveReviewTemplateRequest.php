<?php

namespace App\Http\Requests;

use App\Models\ReviewTemplate;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class SaveReviewTemplateRequest extends FormRequest
{
    private const WEIGHT_TOTAL = 100;

    private const WEIGHT_SCALE = 2;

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
            'applies_to' => ['nullable', 'string', 'max:100'],
            'scale_labels' => ['required', 'array', 'size:'.ReviewTemplate::SCALE_SIZE],
            'scale_labels.*' => ['required', 'string', 'max:50', 'distinct:ignore_case'],
            'has_observations' => ['required', 'boolean'],
            'sections' => ['required', 'array', 'min:1', 'max:10'],
            'sections.*.title' => ['required', 'string', 'max:150'],
            'sections.*.criteria' => ['required', 'array', 'min:1', 'max:30'],
            'sections.*.criteria.*.description' => ['required', 'string', 'max:500'],
            'sections.*.criteria.*.weight' => ['required', 'numeric', 'gt:0', 'max:100', 'decimal:0,'.self::WEIGHT_SCALE],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectDuplicateName($validator),
            fn (Validator $validator) => $this->rejectWrongWeightTotal($validator),
        ];
    }

    /**
     * @return list<array{title: string, sort_order: int, criteria: list<array{description: string, weight: string, sort_order: int}>}>
     */
    public function buildSectionAttributes(): array
    {
        $sectionAttributes = [];

        foreach (array_values($this->validated('sections')) as $sectionPosition => $submittedSection) {
            $sectionAttributes[] = [
                'title' => $submittedSection['title'],
                'sort_order' => $sectionPosition + 1,
                'criteria' => $this->buildCriterionAttributes($submittedSection['criteria']),
            ];
        }

        return $sectionAttributes;
    }

    /**
     * @param  list<array{description: string, weight: mixed}>  $submittedCriteria
     * @return list<array{description: string, weight: string, sort_order: int}>
     */
    private function buildCriterionAttributes(array $submittedCriteria): array
    {
        $criterionAttributes = [];

        foreach (array_values($submittedCriteria) as $criterionPosition => $submittedCriterion) {
            $criterionAttributes[] = [
                'description' => $submittedCriterion['description'],
                'weight' => (string) BigDecimal::of((string) $submittedCriterion['weight'])->toScale(self::WEIGHT_SCALE),
                'sort_order' => $criterionPosition + 1,
            ];
        }

        return $criterionAttributes;
    }

    // resolved here, not in rules(), so an id that does not exist still validates first and answers 404 afterwards
    private function rejectDuplicateName(Validator $validator): void
    {
        if ($validator->errors()->has('name')) {
            return;
        }

        $isTaken = ReviewTemplate::withSameName($this->input('name'))
            ->when($this->route('id') !== null, fn ($query) => $query->where('id', '!=', $this->route('id')))
            ->exists();

        if ($isTaken) {
            $validator->errors()->add('name', ReviewTemplate::DUPLICATE_NAME_MESSAGE);
        }
    }

    // only when every other rule passed, so every weight is a clean 2-decimal number
    private function rejectWrongWeightTotal(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $weightTotal = collect($this->input('sections'))
            ->pluck('criteria')
            ->flatten(1)
            ->reduce(fn (BigDecimal $total, array $criterion) => $total->plus(BigDecimal::of((string) $criterion['weight'])), BigDecimal::zero());

        if (! $weightTotal->isEqualTo(self::WEIGHT_TOTAL)) {
            $validator->errors()->add('sections', sprintf(ReviewTemplate::WEIGHT_TOTAL_MESSAGE, $weightTotal->toScale(self::WEIGHT_SCALE)));
        }
    }
}
