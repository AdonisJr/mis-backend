<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Support\AnnualizationPreviewBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreAnnualizationRunRequest extends FormRequest
{
    public const OPEN_RUNS_MESSAGE = 'Employee %s has a payroll run of the year that is not approved or cancelled yet.';

    public const SEPARATED_MESSAGE = 'Employee %s is separated. Final pay annualizes the separation year.';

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

    private function rejectUnsuitableEmployees(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['pay_date', 'employee_ids', 'employee_ids.*'])) {
            return;
        }

        $employeeIds = array_map('intval', $this->input('employee_ids'));
        $employees = Employee::whereIn('id', $employeeIds)->get()->keyBy('id');
        $openIds = PayrollRun::listEmployeeIdsInRuns(AnnualizationPreviewBuilder::queryOpenRunsIn(CarbonImmutable::parse($this->input('pay_date'))->year), $employeeIds);

        foreach ($employeeIds as $index => $employeeId) {
            $employee = $employees->get($employeeId);
            $message = match (true) {
                $employee->isSeparated() => sprintf(self::SEPARATED_MESSAGE, $employee->employee_no),
                in_array($employeeId, $openIds, true) => sprintf(self::OPEN_RUNS_MESSAGE, $employee->employee_no),
                default => null,
            };

            if ($message !== null) {
                $validator->errors()->add('employee_ids.'.$index, $message);
            }
        }
    }
}
