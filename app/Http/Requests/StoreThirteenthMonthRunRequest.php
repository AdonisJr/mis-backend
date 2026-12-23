<?php

namespace App\Http\Requests;

use App\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreThirteenthMonthRunRequest extends FormRequest
{
    public const SERVICE_MESSAGE = 'Employee %s has less than one month of service on the pay date.';

    public const SEPARATED_MESSAGE = 'Employee %s is separated. Final pay settles the 13th month.';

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
            'pay_date' => ['bail', 'required', 'date_format:Y-m-d'],
            'percent' => ListThirteenthMonthRequest::PERCENT_RULES,
            'employee_ids' => ['bail', 'required', 'array', 'min:1', 'max:'.StorePayrollRunRequest::EMPLOYEE_MAX],
            'employee_ids.*' => ['bail', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, 'distinct', Rule::exists('employees', 'id')],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectUnsuitableEmployees($validator)];
    }

    // one month of service is inclusive on the edge day; subMonthNoOverflow keeps 03-31 at 02-28
    private function rejectUnsuitableEmployees(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['pay_date', 'employee_ids', 'employee_ids.*'])) {
            return;
        }

        $cutoff = CarbonImmutable::parse($this->input('pay_date'))->subMonthNoOverflow()->toDateString();
        $employees = Employee::whereIn('id', $this->input('employee_ids'))->get()->keyBy('id');

        foreach ($this->input('employee_ids') as $index => $employeeId) {
            $employee = $employees->get($employeeId);
            $message = match (true) {
                $employee->isSeparated() => sprintf(self::SEPARATED_MESSAGE, $employee->employee_no),
                $employee->hire_date !== null && $employee->hire_date->toDateString() > $cutoff => sprintf(self::SERVICE_MESSAGE, $employee->employee_no),
                default => null,
            };

            if ($message !== null) {
                $validator->errors()->add('employee_ids.'.$index, $message);
            }
        }
    }
}
