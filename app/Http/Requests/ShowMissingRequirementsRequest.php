<?php

namespace App\Http\Requests;

use App\Models\GradeLevel;
use App\Models\RequirementType;
use App\Models\SchoolYear;
use App\Models\Section;
use App\Models\Term;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ShowMissingRequirementsRequest extends FormRequest
{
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
            'school_year_id' => StoreSectionRequest::buildIdRules('nullable', SchoolYear::class),
            'term_id' => StoreSectionRequest::buildIdRules('nullable', Term::class),
            'grade_level_id' => StoreSectionRequest::buildIdRules('nullable', GradeLevel::class),
            'section_id' => StoreSectionRequest::buildIdRules('nullable', Section::class),
            'requirement_type_id' => StoreSectionRequest::buildIdRules('nullable', RequirementType::class),
        ];
    }
}
