<?php

namespace App\Http\Requests;

use App\Support\LoanRemittanceBuilder;
use Illuminate\Validation\Rule;

class ShowLoanRemittanceRequest extends ShowGovernmentMonthReportRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [...parent::rules(), 'agency' => ['nullable', 'string', Rule::in(LoanRemittanceBuilder::AGENCIES)]];
    }
}
