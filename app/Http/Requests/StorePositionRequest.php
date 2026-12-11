<?php

namespace App\Http\Requests;

use App\Models\Department;
use App\Models\Position;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StorePositionRequest extends FormRequest
{
    public const TITLE_TAKEN_MESSAGE = 'The title has already been taken.';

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
            'title' => ['required', 'string', 'max:150'],
            'department_id' => ['bail', 'nullable', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists(Department::class, 'id')->where(fn ($query) => $this->buildDepartmentScope($query))],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectTakenTitle($validator)];
    }

    /**
     * @return array<string, mixed> the position columns; an optional column left out of the body is cleared
     */
    public function buildPositionAttributes(): array
    {
        $validatedFields = $this->validated();

        return [
            'title' => $validatedFields['title'],
            'department_id' => $validatedFields['department_id'] ?? null,
        ];
    }

    /** @return Builder<Position> */
    protected function buildSameTitleQuery(): Builder
    {
        return Position::query()->withSameTitle($this->input('title'));
    }

    protected function buildDepartmentScope(QueryBuilder $departmentQuery): void
    {
        $departmentQuery->where('is_active', true);
    }

    private function rejectTakenTitle(Validator $validator): void
    {
        if ($validator->errors()->has('title') || ! $this->buildSameTitleQuery()->exists()) {
            return;
        }

        $validator->errors()->add('title', self::TITLE_TAKEN_MESSAGE);
    }
}
