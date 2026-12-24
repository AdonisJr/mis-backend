<?php

namespace App\Http\Requests;

use App\Models\HrDocumentType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreHrDocumentTypeRequest extends FormRequest
{
    public const NAME_TAKEN_MESSAGE = 'The name has already been taken.';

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
            'description' => ['nullable', 'string', 'max:1000'],
            'is_employee_visible' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectTakenName($validator)];
    }

    /**
     * @return array<string, mixed> the type columns; an optional column left out of the body is cleared
     */
    public function buildTypeAttributes(): array
    {
        $validatedFields = $this->validated();

        return [
            'name' => $validatedFields['name'],
            'description' => $validatedFields['description'] ?? null,
            'is_employee_visible' => (bool) ($validatedFields['is_employee_visible'] ?? false),
        ];
    }

    /** @return Builder<HrDocumentType> */
    protected function buildSameNameQuery(): Builder
    {
        return HrDocumentType::query()->withSameName($this->input('name'));
    }

    private function rejectTakenName(Validator $validator): void
    {
        if ($validator->errors()->has('name') || ! $this->buildSameNameQuery()->exists()) {
            return;
        }

        $validator->errors()->add('name', self::NAME_TAKEN_MESSAGE);
    }
}
