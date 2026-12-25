<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesSelfServiceEmployee;
use App\Models\PerformanceReview;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListReviewQueueRequest extends FormRequest
{
    use ResolvesSelfServiceEmployee;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'review_cycle_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', Rule::in(PerformanceReview::STATUSES)],
        ];
    }
}
