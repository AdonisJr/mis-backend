<?php

namespace App\Http\Requests;

use App\Models\GovernmentClaim;
use App\Models\Student;
use Illuminate\Contracts\Validation\ValidationRule;

class StoreGovernmentClaimRequest extends ListEligibleGovernmentStudentsRequest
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
            'claim_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reference_no' => ['nullable', 'string', 'max:50'],
            'remarks' => ['nullable', 'string', 'max:500'],
            ...self::buildStudentIdRules(),
        ];
    }

    /** @return array<string, array<mixed>> */
    public static function buildStudentIdRules(): array
    {
        return [
            'student_ids' => ['required', 'array', 'min:1', 'max:'.GovernmentClaim::MAX_LINES],
            'student_ids.*' => [...StoreSectionRequest::buildIdRules('required', Student::class), 'distinct'],
        ];
    }
}
