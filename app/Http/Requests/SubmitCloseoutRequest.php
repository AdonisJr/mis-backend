<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;

class SubmitCloseoutRequest extends ShowMyCloseoutDayRequest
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
            'remark' => ['nullable', 'string', 'max:500'],
        ];
    }
}
