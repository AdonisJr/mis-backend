<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesTimekeepingDecision;
use App\Models\OvertimeRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class DecideOvertimeRequestRequest extends FormRequest
{
    use AuthorizesTimekeepingDecision;

    private ?OvertimeRequest $timekeepingRequest = null;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [];
    }

    protected function findTimekeepingRequest(): OvertimeRequest
    {
        return $this->timekeepingRequest ??= OvertimeRequest::with('employee.department.head')->findOrFail($this->route('id'));
    }
}
