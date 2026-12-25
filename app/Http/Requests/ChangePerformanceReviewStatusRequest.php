<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesPerformanceReviewWrite;
use App\Models\PerformanceReview;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ChangePerformanceReviewStatusRequest extends FormRequest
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
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    protected function findPerformanceReview(): PerformanceReview
    {
        return PerformanceReview::with('employee')->findOrFail($this->route('id'));
    }
}
