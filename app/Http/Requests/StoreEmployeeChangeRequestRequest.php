<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesSelfServiceEmployee;
use App\Models\EmployeeChangeRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreEmployeeChangeRequestRequest extends FormRequest
{
    use ResolvesSelfServiceEmployee;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'requested_values' => ['required', 'array', 'min:1', 'array:'.implode(',', EmployeeChangeRequest::CHANGEABLE_FIELDS)],
            'requested_values.address' => ['nullable', 'string', 'max:500'],
            'requested_values.contact' => ['nullable', 'string', 'max:20'],
            'requested_values.personal_email' => ['nullable', 'email', 'max:150'],
            'requested_values.emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'requested_values.emergency_contact_relationship' => ['nullable', 'string', 'max:50'],
            'requested_values.emergency_contact_number' => ['nullable', 'string', 'max:20'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectUnchangedValues($validator),
            fn (Validator $validator) => $this->rejectPendingRequest($validator),
        ];
    }

    /** @return array<string, string|null> only the submitted fields that differ from the current record */
    public function listChangedValues(): array
    {
        $employee = $this->findOwnEmployee();

        return array_filter(
            $this->input('requested_values'),
            fn ($newValue, string $field) => $newValue !== $employee->{$field},
            ARRAY_FILTER_USE_BOTH,
        );
    }

    private function rejectUnchangedValues(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty() || $this->listChangedValues() !== []) {
            return;
        }

        $validator->errors()->add('requested_values', EmployeeChangeRequest::UNCHANGED_MESSAGE);
    }

    private function rejectPendingRequest(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty() || ! $this->hasPendingRequest()) {
            return;
        }

        $validator->errors()->add('requested_values', EmployeeChangeRequest::PENDING_EXISTS_MESSAGE);
    }

    private function hasPendingRequest(): bool
    {
        return $this->findOwnEmployee()->changeRequests()->where('status', EmployeeChangeRequest::STATUS_PENDING)->exists();
    }
}
