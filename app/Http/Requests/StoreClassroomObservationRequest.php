<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesPerformanceReviewWrite;
use App\Models\PerformanceReview;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreClassroomObservationRequest extends FormRequest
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
            'observed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'observer_name' => ['required', 'string', 'max:150'],
            'class_label' => ['required', 'string', 'max:150'],
            'score' => ['required', 'integer', 'between:1,5'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    protected function findPerformanceReview(): PerformanceReview
    {
        return PerformanceReview::with('employee')->findOrFail($this->route('id'));
    }
}
