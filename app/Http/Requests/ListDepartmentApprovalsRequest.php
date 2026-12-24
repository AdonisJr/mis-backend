<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesSelfServiceEmployee;
use Illuminate\Foundation\Http\FormRequest;

class ListDepartmentApprovalsRequest extends FormRequest
{
    use ResolvesSelfServiceEmployee;

    public const NOT_HEAD_MESSAGE = 'Only a department head has an approval queue.';

    public function authorize(): bool
    {
        return $this->user()->employee()->exists() && $this->findOwnEmployee()->isDepartmentHead();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    protected function resolveNotPermittedMessage(): string
    {
        return $this->user()->employee()->exists() ? self::NOT_HEAD_MESSAGE : self::NO_EMPLOYEE_MESSAGE;
    }
}
