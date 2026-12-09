<?php

namespace App\Http\Requests;

use App\Models\DiscountType;
use App\Models\SchoolYear;
use Illuminate\Contracts\Validation\ValidationRule;

class ShowGovernmentReceivablesRequest extends ShowAsOfReportRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'school_year_id' => StoreSectionRequest::buildIdRules('nullable', SchoolYear::class),
            'discount_type_id' => StoreSectionRequest::buildIdRules('nullable', DiscountType::class),
        ];
    }
}
