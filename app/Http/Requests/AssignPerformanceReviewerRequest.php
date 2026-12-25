<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesPerformanceReviewWrite;
use App\Models\Employee;
use App\Models\PerformanceReview;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssignPerformanceReviewerRequest extends FormRequest
{
    use AuthorizesPerformanceReviewWrite;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'reviewer_employee_id' => [
                'present', 'nullable', 'integer',
                Rule::exists('employees', 'id')->whereIn('employment_status', Employee::ACTIVE_STATUSES),
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['reviewer_employee_id.exists' => PerformanceReview::INACTIVE_REVIEWER_MESSAGE];
    }

    protected function findPerformanceReview(): PerformanceReview
    {
        return PerformanceReview::with('employee')->findOrFail($this->route('id'));
    }
}
