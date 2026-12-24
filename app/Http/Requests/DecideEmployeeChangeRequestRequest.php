<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RefusesWithMessage;
use App\Models\EmployeeChangeRequest;
use Illuminate\Foundation\Http\FormRequest;

class DecideEmployeeChangeRequestRequest extends FormRequest
{
    use RefusesWithMessage;

    // an unknown id answers 404 before the row refusal
    public function authorize(): bool
    {
        $changeRequest = EmployeeChangeRequest::with('employee')->findOrFail($this->route('id'));
        $userId = $this->user()->id;

        return (int) $changeRequest->requested_by_user_id !== $userId && (int) $changeRequest->employee->user_id !== $userId;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    protected function resolveNotPermittedMessage(): string
    {
        return EmployeeChangeRequest::SELF_DECISION_MESSAGE;
    }
}
