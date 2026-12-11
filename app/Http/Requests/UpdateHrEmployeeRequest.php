<?php

namespace App\Http\Requests;

use App\Models\Employee;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateHrEmployeeRequest extends StoreHrEmployeeRequest
{
    public const BANK_ACCOUNT_REQUIRED_MESSAGE = 'The bank account no field is required when payment method is bank.';

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectMissingBankAccount($validator)];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildExtraRules(): array
    {
        return ['employment_status' => ['required', 'string', Rule::in(Employee::ACTIVE_STATUSES)]];
    }

    /**
     * @return list<string>
     */
    protected function buildSensitivePresence(): array
    {
        // an absent key keeps the stored value, a null clears it
        return ['sometimes', 'nullable'];
    }

    // the department or position the employee already holds stays selectable when it was deactivated since
    protected function buildCatalogScope(QueryBuilder $catalogQuery, string $column): void
    {
        $currentValue = Employee::whereKey($this->route('id'))->value($column);

        $catalogQuery->where(fn ($scope) => $scope->where('is_active', true)->orWhere('id', $currentValue));
    }

    private function rejectMissingBankAccount(Validator $validator): void
    {
        if ($validator->errors()->has('bank_account_no') || $this->input('payment_method') !== Employee::PAYMENT_METHOD_BANK || $this->has('bank_account_no')) {
            return;
        }

        $employee = Employee::find($this->route('id'));

        if ($employee !== null && $employee->bank_account_no === null) {
            $validator->errors()->add('bank_account_no', self::BANK_ACCOUNT_REQUIRED_MESSAGE);
        }
    }
}
