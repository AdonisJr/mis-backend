<?php

namespace App\Http\Requests;

use App\Models\GradeLevel;
use App\Models\RequirementType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreRequirementTypeRequest extends FormRequest
{
    public const NAME_TAKEN_MESSAGE = 'The name has already been taken.';

    public const CODE_TAKEN_MESSAGE = 'The code has already been taken.';

    private const DISPLAY_ORDER_MAX = 9999;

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
            'code' => ['required', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:1000'],
            'applies_to' => ['required', 'string', Rule::in(RequirementType::APPLIES_TO_VALUES)],
            'grade_level_ids' => ['nullable', 'array', 'list'],
            'grade_level_ids.*' => ['bail', 'required', 'integer', 'distinct', Rule::exists(GradeLevel::class, 'id')],
            'is_required' => ['required', 'boolean'],
            'display_order' => ['bail', 'required', 'integer', 'min:0', 'max:'.self::DISPLAY_ORDER_MAX],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectTakenName($validator),
            fn (Validator $validator) => $this->rejectTakenCode($validator),
        ];
    }

    /**
     * @return array<string, mixed> the type columns; an optional column left out of the body is cleared
     */
    public function buildTypeAttributes(): array
    {
        $validatedFields = $this->validated();

        return [
            'name' => $validatedFields['name'],
            'code' => $validatedFields['code'],
            'description' => $validatedFields['description'] ?? null,
            'applies_to' => $validatedFields['applies_to'],
            'is_required' => $validatedFields['is_required'],
            'display_order' => $validatedFields['display_order'],
        ];
    }

    /**
     * @return list<int>
     */
    public function buildGradeLevelIds(): array
    {
        return array_values(array_unique($this->validated('grade_level_ids') ?? []));
    }

    protected function prepareForValidation(): void
    {
        $typeCode = $this->input('code');

        if (! is_string($typeCode)) {
            return;
        }

        // stored upper-case, so a case-insensitive uniqueness check needs no special index
        $this->merge(['code' => mb_strtoupper(trim($typeCode))]);
    }

    /** @return Builder<RequirementType> */
    protected function buildSameNameQuery(): Builder
    {
        return RequirementType::query()->withSameName($this->input('name'));
    }

    /** @return Builder<RequirementType> */
    protected function buildSameCodeQuery(): Builder
    {
        return RequirementType::query()->withSameCode($this->input('code'));
    }

    private function rejectTakenName(Validator $validator): void
    {
        if ($validator->errors()->has('name') || ! $this->buildSameNameQuery()->exists()) {
            return;
        }

        $validator->errors()->add('name', self::NAME_TAKEN_MESSAGE);
    }

    private function rejectTakenCode(Validator $validator): void
    {
        if ($validator->errors()->has('code') || ! $this->buildSameCodeQuery()->exists()) {
            return;
        }

        $validator->errors()->add('code', self::CODE_TAKEN_MESSAGE);
    }
}
