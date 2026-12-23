<?php

namespace App\Http\Requests;

use App\Models\PayrollRunLine;
use Illuminate\Contracts\Validation\ValidationRule;

class RecordPayrollLinePaymentRequest extends RecordPayrollRunPaymentRequest
{
    public const MAX_LINES = 500;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'line_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'line_ids.*' => [...StoreSectionRequest::buildIdRules('required', PayrollRunLine::class), 'distinct'],
        ];
    }
}
