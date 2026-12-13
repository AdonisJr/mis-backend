<?php

namespace App\Http\Requests;

use App\Models\Employee;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreOvertimeRequestRequest extends FormRequest
{
    public const HOURS_MAX = 24;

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
            'employee_id' => StoreSectionRequest::buildIdRules('required', Employee::class),
            'date' => ['required', 'date_format:Y-m-d'],
            'hours' => ['bail', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.self::HOURS_MAX],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
