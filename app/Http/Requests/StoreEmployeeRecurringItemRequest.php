<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\EmployeeRecurringItem;
use App\Models\PayItemType;
use App\Models\PaySchedule;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreEmployeeRecurringItemRequest extends FormRequest
{
    public const SYSTEM_TYPE_MESSAGE = 'A system pay item type cannot be a recurring item.';

    public const CUTOFF_SCHEDULE_MESSAGE = 'Only a semi-monthly pay schedule can target the first or second cut-off.';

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
            'pay_item_type_id' => StoreSectionRequest::buildIdRules('required', PayItemType::class),
            'amount' => StoreEmployeeLoanRequest::MONEY_RULES,
            'amount_basis' => ['required', 'string', Rule::in(EmployeeRecurringItem::AMOUNT_BASES)],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'cutoff' => ['required', 'string', Rule::in(EmployeeRecurringItem::CUTOFFS)],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectSystemType($validator),
            fn (Validator $validator) => $this->rejectCutoffWithoutSemiMonthly($validator),
        ];
    }

    protected function resolveEmployee(): ?Employee
    {
        return Employee::find((int) $this->route('id'));
    }

    private function rejectSystemType(Validator $validator): void
    {
        if ($validator->errors()->has('pay_item_type_id')) {
            return;
        }

        if (PayItemType::find($this->input('pay_item_type_id'))->is_system) {
            $validator->errors()->add('pay_item_type_id', self::SYSTEM_TYPE_MESSAGE);
        }
    }

    private function rejectCutoffWithoutSemiMonthly(Validator $validator): void
    {
        $employee = $this->resolveEmployee();

        if ($employee === null || $validator->errors()->hasAny(['cutoff', 'start_date']) || $this->input('cutoff') === EmployeeRecurringItem::CUTOFF_EVERY) {
            return;
        }

        $assignment = $employee->findPayScheduleAssignmentOn(CarbonImmutable::parse($this->input('start_date')));

        if ($assignment?->paySchedule->frequency !== PaySchedule::FREQUENCY_SEMI_MONTHLY) {
            $validator->errors()->add('cutoff', self::CUTOFF_SCHEDULE_MESSAGE);
        }
    }
}
