<?php

namespace App\Http\Requests;

class UndoYearEndCloseRequest extends YearEndCloseRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
