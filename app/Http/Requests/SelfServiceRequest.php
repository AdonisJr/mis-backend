<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesSelfServiceEmployee;
use Illuminate\Foundation\Http\FormRequest;

class SelfServiceRequest extends FormRequest
{
    use ResolvesSelfServiceEmployee;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
