<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesTimekeepingDecision;
use App\Models\LeaveRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class DecideLeaveRequestRequest extends FormRequest
{
    use AuthorizesTimekeepingDecision;

    private ?LeaveRequest $timekeepingRequest = null;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [];
    }

    protected function findTimekeepingRequest(): LeaveRequest
    {
        return $this->timekeepingRequest ??= LeaveRequest::with('employee.department.head')->findOrFail($this->route('id'));
    }
}
