<?php

namespace App\Http\Requests;

use App\Models\DiscountType;
use App\Models\SchoolYear;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ListEligibleGovernmentStudentsRequest extends FormRequest
{
    public const NOT_GOVERNMENT_MESSAGE = 'Choose a government discount type.';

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
            'school_year_id' => StoreSectionRequest::buildIdRules('required', SchoolYear::class),
            'discount_type_id' => StoreSectionRequest::buildIdRules('required', DiscountType::class),
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectNonGovernmentType($validator)];
    }

    private function rejectNonGovernmentType(Validator $validator): void
    {
        if ($validator->errors()->has('discount_type_id')) {
            return;
        }

        $discountType = DiscountType::find($this->integer('discount_type_id'));

        if ($discountType->source !== DiscountType::SOURCE_GOVERNMENT) {
            $validator->errors()->add('discount_type_id', self::NOT_GOVERNMENT_MESSAGE);
        }
    }
}
