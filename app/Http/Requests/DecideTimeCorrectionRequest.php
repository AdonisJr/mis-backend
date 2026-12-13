<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesTimekeepingDecision;
use App\Models\TimeCorrection;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class DecideTimeCorrectionRequest extends FormRequest
{
    use AuthorizesTimekeepingDecision;

    private ?TimeCorrection $timekeepingRequest = null;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [];
    }

    protected function findTimekeepingRequest(): TimeCorrection
    {
        return $this->timekeepingRequest ??= TimeCorrection::with('employee.department.head')->findOrFail($this->route('id'));
    }
}
