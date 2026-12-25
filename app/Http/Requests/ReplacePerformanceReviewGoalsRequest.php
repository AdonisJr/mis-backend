<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesPerformanceReviewWrite;
use App\Models\PerformanceReview;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ReplacePerformanceReviewGoalsRequest extends FormRequest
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
            'goals' => ['present', 'array', 'max:20'],
            'goals.*' => ['required', 'string', 'max:500'],
        ];
    }

    protected function findPerformanceReview(): PerformanceReview
    {
        return PerformanceReview::with('employee')->findOrFail($this->route('id'));
    }
}
